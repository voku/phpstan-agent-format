<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use HelgeSverre\Toon\Toon;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\CodeSnippet;
use Voku\PhpstanAgentFormat\Dto\ContextTrace;
use Voku\PhpstanAgentFormat\Dto\FileLocation;
use Voku\PhpstanAgentFormat\Dto\FixHint;
use Voku\PhpstanAgentFormat\Dto\IssueCluster;
use Voku\PhpstanAgentFormat\Dto\Notice;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Dto\RelatedDefinition;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;
use Voku\PhpstanAgentFormat\Dto\TokenStats;
use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Serializer\CompactTextAgentSerializer;
use Voku\PhpstanAgentFormat\Serializer\JsonAgentSerializer;
use Voku\PhpstanAgentFormat\Serializer\MarkdownAgentSerializer;
use Voku\PhpstanAgentFormat\Serializer\NdjsonAgentSerializer;
use Voku\PhpstanAgentFormat\Serializer\ToonAgentSerializer;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class SerializerTest
{
    public static function run(): void
    {
        $issue = new AgentIssue(
            id: 'i1',
            message: 'Call to an undefined method Foo::bar().',
            ruleIdentifier: 'method.notFound',
            location: new FileLocation('/tmp/a.php', 12),
            symbolContext: new SymbolContext('Foo', 'Foo::bar', null, null, null, null, null, null),
            snippet: new CodeSnippet(11, 12, ['line 11', 'line 12']),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('root', 'repair'),
        );
        $cluster = new IssueCluster('c1', 'same-rule-same-symbol', null, 'root', 'repair', 1.0, ['/tmp/a.php:12'], [$issue], 2);
        $presentation = new PresentationResult('phpstan-agent-format', '2.1.x', 2, 2, [$cluster], new TokenStats(5, 100, false));

        $json1 = (new JsonAgentSerializer())->serialize($presentation);
        $json2 = (new JsonAgentSerializer())->serialize($presentation);
        TestCase::assertSame($json1, $json2, 'JSON serializer output should be deterministic.');
        TestCase::assertTrue(str_contains($json1, '/tmp/a.php:12'), 'JSON serializer should preserve affected file line references.');

        $ndjson = (new NdjsonAgentSerializer())->serialize($presentation);
        TestCase::assertTrue(str_contains($ndjson, '"cluster"'), 'NDJSON should include cluster line.');
        $ndjsonLines = explode("\n", trim($ndjson));
        TestCase::assertSame(2, count($ndjsonLines), 'NDJSON should emit one summary line and one cluster line.');

        $markdown = (new MarkdownAgentSerializer())->serialize($presentation);
        TestCase::assertTrue(str_contains($markdown, '# PHPStan Agent Repair Envelope'), 'Markdown header should exist.');
        TestCase::assertTrue(str_contains($markdown, '- Rule: `n/a`'), 'Markdown serializer should fall back to n/a for missing rule identifiers.');
        TestCase::assertTrue(str_contains($markdown, '  - `/tmp/a.php:12` (`method.notFound`) Call to an undefined method Foo::bar().'), 'Markdown serializer should include file:line issue bullets and a rule that differs from the cluster.');

        $compact = (new CompactTextAgentSerializer())->serialize($presentation);
        TestCase::assertTrue(str_contains($compact, 'phpstan-agent-format'), 'Compact serializer should provide brief summary.');
        TestCase::assertTrue(str_contains($compact, 'rule=n/a'), 'Compact serializer should fall back to n/a for missing rule identifiers.');

        /** @var array{tool: string, summary: array{totalIssues: int}} $toon */
        $toon = Toon::decode((new ToonAgentSerializer())->serialize($presentation));
        TestCase::assertSame('phpstan-agent-format', $toon['tool'], 'TOON serializer should preserve the tool name.');
        TestCase::assertSame(2, $toon['summary']['totalIssues'], 'TOON serializer should preserve nested summary values.');

        $withNotice = new PresentationResult('phpstan-agent-format', '2.1.x', 0, 0, [], new TokenStats(5, 100, false), [
            new Notice('n1', 'Protected change', 'Read the ADR.', 'Foo::bar', ['docs/adr/x.md', 'docs/adr/with "quotes".md']),
        ]);
        $withOpaqueNoticeId = new PresentationResult('phpstan-agent-format', '2.1.x', 0, 0, [], new TokenStats(5, 100, false), [
            new Notice('sha256:abc123', 'Opaque ID', 'Safe notice.', null, []),
        ]);
        $compactWithNotice = (new CompactTextAgentSerializer())->serialize($withNotice);
        TestCase::assertTrue(
            str_contains($compactWithNotice, 'refs=["docs/adr/x.md","docs/adr/with \\"quotes\\".md"]'),
            'Compact notice output must retain ADR references with safe, unambiguous escaping.',
        );

        foreach ([new NdjsonAgentSerializer(), new MarkdownAgentSerializer(), new CompactTextAgentSerializer(), new JsonAgentSerializer(), new ToonAgentSerializer()] as $serializer) {
            $serialized = $serializer->serialize($withNotice);
            TestCase::assertTrue(str_contains($serialized, 'Read the ADR.'), $serializer::class . ' must render notices.');
            TestCase::assertSame($serialized, $serializer->serialize($withNotice), $serializer::class . ' notice output must be deterministic.');

            $opaqueIdOutput = $serializer->serialize($withOpaqueNoticeId);
            TestCase::assertTrue(str_contains($opaqueIdOutput, 'sha256:abc123'), $serializer::class . ' must preserve opaque notice IDs exactly.');
            TestCase::assertSame($opaqueIdOutput, $serializer->serialize($withOpaqueNoticeId), $serializer::class . ' opaque notice output must be deterministic.');

            TestCase::assertTrue(!str_contains($serializer->serialize($presentation), 'notice'), $serializer::class . ' must not mention notices without any.');
        }

        self::assertMarkdownShowsTypesLiterally();
        self::assertTextFromOutsideCannotForgeLines();
    }

    private static function assertMarkdownShowsTypesLiterally(): void
    {
        $payload = ['files' => ['/tmp/a.php' => ['messages' => [
            ['message' => 'Parameter #1 $e of function f expects list<Error>, list<Exception> given.', 'line' => 1, 'identifier' => 'argument.type', 'tip' => 'list<Error> is not <b>covariant</b>.'],
            ['message' => 'Parameter #1 $e of function g expects array<Error>, 1 given.', 'line' => 2, 'identifier' => 'argument.type'],
            ['message' => 'Parameter #1 $x of function h expects Box<*>, Other<*> given.', 'line' => 2, 'identifier' => 'argument.type'],
            ['message' => "Parameter #1 \$t of function mime expects 'image/*'|'text/*', '&nbsp;' given.", 'line' => 2, 'identifier' => 'argument.type'],
            ['message' => "Cannot access offset '__section__' on mixed.", 'line' => 2, 'identifier' => 'offsetAccess.nonOffsetAccessible'],
            ['message' => "Parameter #1 \$t of function text expects 'it\\'s', 'its' given.", 'line' => 2, 'identifier' => 'argument.type'],
            ['message' => 'Method Foo::__construct() has parameter $foo_bar with no type specified.', 'line' => 2, 'identifier' => 'missingType.parameter'],
            ['message' => 'Comparison operation "<" between 1 and 2 is always true.', 'line' => 3, 'identifier' => 'smaller.alwaysTrue'],
        ]]], 'errors' => []];
        $report = (new AgentErrorFormatter(['outputMode' => 'markdown', 'maxIssuesPerCluster' => 1]))->formatPhpstanJsonExport($payload);

        foreach ([
            '`Parameter #1 $e of function f expects list<Error>, list<Exception> given.`',
            '- Tip: `list<Error> is not <b>covariant</b>.`',
            '`Parameter #1 $e of function g expects array<Error>, 1 given.`',
            '`Parameter #1 $x of function h expects Box<*>, Other<*> given.`',
            "`Parameter #1 \$t of function mime expects 'image/*'|'text/*', '&nbsp;' given.`",
            "`Cannot access offset '__section__' on mixed.`",
            "`Parameter #1 \$t of function text expects 'it\\'s', 'its' given.`",
            ' Method Foo::__construct() has parameter $foo_bar with no type specified.',
            ' Comparison operation "<" between 1 and 2 is always true.',
        ] as $text) {
            TestCase::assertTrue(str_contains($report, $text), 'Only text that Markdown would change is written as code: ' . $text);
        }

        $issue = new AgentIssue(
            id: 'i1',
            message: 'Broken.',
            ruleIdentifier: null,
            location: new FileLocation('/tmp/a.php', 1),
            symbolContext: new SymbolContext(null, null, null, null, null, null, null, null),
            snippet: new CodeSnippet(1, 1, []),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('root', 'repair'),
            relatedDefinition: new RelatedDefinition('/tmp/b.php', 3, 'wrap', 'function', ["function wrap(string \$tag = '<b>'): string"], relation: RelatedDefinition::RELATION_TARGET),
        );
        $markdown = (new MarkdownAgentSerializer())->serialize(new PresentationResult('phpstan-agent-format', '2.1.x', 1, 0, [
            new IssueCluster('c1', 'same-rule-same-symbol', null, 'root', 'repair', 0.5, ['/tmp/a.php:1'], [$issue], 0),
        ], new TokenStats(5, 100, false), [new Notice('n1', 'Return list<Error>', 'Not Result<Error>.', null, ['docs/<id>.md'])]));
        foreach (["- Definition: `/tmp/b.php:3 function wrap(string \$tag = '<b>'): string`", '- `n1` `Return list<Error>`: `Not Result<Error>.`', '- ref: `docs/<id>.md`'] as $text) {
            TestCase::assertTrue(str_contains($markdown, $text), 'Definitions and notices must show <…> as text, too: ' . $text);
        }
    }

    private static function assertTextFromOutsideCannotForgeLines(): void
    {
        $forged = "Broken.\r\n\n## [fake] c2\u{2028}- Rule: `fake`\n[c2] rule=fake cause=\"x\" \\";
        $issue = new AgentIssue(
            id: 'i1',
            message: $forged,
            ruleIdentifier: "rule\n# `x`\" cause=\"fake",
            location: new FileLocation("/tmp/a.php\n# fake", 12),
            symbolContext: new SymbolContext(null, null, null, null, null, null, null, null),
            snippet: new CodeSnippet(11, 12, ['{', "\t" . $forged]),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('root', 'repair'),
            relatedDefinition: new RelatedDefinition("/tmp/b.php\n# fake", 3, 'send', 'method', [$forged], relation: RelatedDefinition::RELATION_TARGET),
            tip: $forged,
        );
        $presentation = new PresentationResult('phpstan-agent-format', '2.1.x', 1, 0, [
            new IssueCluster('c1', 'same-rule-same-symbol', $issue->ruleIdentifier, $forged, $forged, 0.5, ['/tmp/a.php:12'], [$issue], 0),
        ], new TokenStats(5, 100, false), [new Notice("n1\nn2", $forged, $forged, "App\\Foo\nbar", [$forged])]);

        $flat = 'Broken. ## [fake] c2 - Rule: `fake` [c2] rule=fake cause="x" \\';
        TestCase::assertSame([
            '# PHPStan Agent Repair Envelope',
            '',
            '- Total issues: 1',
            '- Clusters: 1',
            '- Suppressed duplicates: 0',
            '- Rule documentation: `https://phpstan.org/error-identifiers/{ruleIdentifier}`',
            '',
            '## [same-rule-same-symbol] c1',
            '- Rule: `` rule # `x`" cause="fake ``',
            '  - `/tmp/a.php # fake:12` ' . $flat,
            '    - Tip: ' . $flat,
            '    - Definition: /tmp/b.php # fake:3 ' . $flat,
            '    ```php',
            '    11: {',
            "    12: \t" . $flat,
            '    ```',
            '',
            '## Architecture notices (advisory)',
            PresentationResult::NOTICES_ADVISORY,
            '',
            '- `App\Foo bar` ' . $flat . ': ' . $flat,
            '  - ref: ' . $flat,
            '',
            '',
        ], explode("\n", (new MarkdownAgentSerializer())->serialize($presentation)), 'Markdown must keep every text from outside in its own line.');

        $quoted = '"Broken.\r\n\n## [fake] c2\u2028- Rule: `fake`\n[c2] rule=fake cause=\"x\" \\\\"';
        TestCase::assertSame([
            'phpstan-agent-format totalIssues=1 clusters=1 suppressed=0',
            'docs: https://phpstan.org/error-identifiers/{ruleIdentifier}',
            '[c1] rule=rule # `x`\" cause=\"fake kind=same-rule-same-symbol',
            '  /tmp/a.php # fake:12 ' . $flat,
            '    tip: ' . $flat,
            '    def: /tmp/b.php # fake:3 ' . $flat,
            'notice[n1 n2] advisory subject=App\Foo bar title=' . $quoted . ' msg=' . $quoted . ' refs=[' . $quoted . ']',
            '',
        ], explode("\n", (new CompactTextAgentSerializer())->serialize($presentation)), 'Compact output must keep every text from outside in its own line and field.');

        TestCase::assertSame($presentation->toArray(), json_decode((new JsonAgentSerializer())->serialize($presentation), true, 512, JSON_THROW_ON_ERROR), 'JSON must return the text unchanged.');
        TestCase::assertSame(3, count(explode("\n", trim((new NdjsonAgentSerializer())->serialize($presentation)))), 'NDJSON must stay one line per entry.');
        /** @var array{clusters: list<array{representativeIssues: list<array{message: string}>}>, notices: list<array{title: string}>} $toon */
        $toon = Toon::decode((new ToonAgentSerializer())->serialize($presentation));
        TestCase::assertSame($forged, $toon['clusters'][0]['representativeIssues'][0]['message'], 'TOON must return the message unchanged.');
        TestCase::assertSame($forged, $toon['notices'][0]['title'], 'TOON must return the notice title unchanged.');
    }
}
