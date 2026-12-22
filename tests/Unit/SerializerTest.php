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
use Voku\PhpstanAgentFormat\Dto\SymbolContext;
use Voku\PhpstanAgentFormat\Dto\TokenStats;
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
        TestCase::assertTrue(str_contains($markdown, '  - `/tmp/a.php:12` Call to an undefined method Foo::bar().'), 'Markdown serializer should include file:line issue bullets.');

        $compact = (new CompactTextAgentSerializer())->serialize($presentation);
        TestCase::assertTrue(str_contains($compact, 'phpstan-agent-format'), 'Compact serializer should provide brief summary.');
        TestCase::assertTrue(str_contains($compact, 'rule=n/a'), 'Compact serializer should fall back to n/a for missing rule identifiers.');

        /** @var array{tool: string, summary: array{totalIssues: int}} $toon */
        $toon = Toon::decode((new ToonAgentSerializer())->serialize($presentation));
        TestCase::assertSame('phpstan-agent-format', $toon['tool'], 'TOON serializer should preserve the tool name.');
        TestCase::assertSame(2, $toon['summary']['totalIssues'], 'TOON serializer should preserve nested summary values.');

        self::assertFixabilityIsCounted($issue);
        self::assertIdentifierDocsAreLinked($issue);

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
    }

    private static function assertFixabilityIsCounted(AgentIssue $issue): void
    {
        $cluster = new IssueCluster('c1', 'same-rule-same-symbol', 'cast.useless', 'root', 'repair', 1.0, ['/tmp/a.php:12', '/tmp/a.php:13'], [$issue], 4, 5);
        $presentation = new PresentationResult('phpstan-agent-format', '2.4.1', 5, 4, [$cluster], new TokenStats(5, 100, false), fixableIssues: 5, fixableIgnoredIssues: 2);

        /** @var array{summary: array{fixableIssues?: int, fixableIgnoredIssues?: int}, clusters: list<array{fixableCount?: int}>} $json */
        $json = json_decode((new JsonAgentSerializer())->serialize($presentation), true, 512, JSON_THROW_ON_ERROR);
        /** @var array{summary: array{fixableIssues?: int, fixableIgnoredIssues?: int}, clusters: list<array{fixableCount?: int}>} $toon */
        $toon = Toon::decode((new ToonAgentSerializer())->serialize($presentation));
        foreach ([$json, $toon] as $decoded) {
            TestCase::assertSame([5, 2, 5], [$decoded['summary']['fixableIssues'] ?? null, $decoded['summary']['fixableIgnoredIssues'] ?? null, $decoded['clusters'][0]['fixableCount'] ?? null], 'The report counts all issues PHPStan can fix.');
        }

        $ndjson = explode("\n", (new NdjsonAgentSerializer())->serialize($presentation));
        TestCase::assertTrue(str_contains($ndjson[0], '"fixableIssues":5,"fixableIgnoredIssues":2'), 'The NDJSON summary line counts fixable issues.');
        TestCase::assertTrue(str_contains($ndjson[1], '"fixableCount":5'), 'The NDJSON cluster line counts fixable issues.');

        $markdown = (new MarkdownAgentSerializer())->serialize($presentation);
        TestCase::assertTrue(str_contains($markdown, "\n- Auto-fixable: 5 (`phpstan analyse --fix`)\n- Auto-fixable, but ignored: 2 (`phpstan analyse --fix-ignored`)\n"), 'The Markdown summary counts fixable issues.');
        TestCase::assertTrue(str_contains($markdown, "\n- Auto-fixable: 5\n"), 'Markdown clusters count fixable issues.');

        $compact = explode("\n", (new CompactTextAgentSerializer())->serialize($presentation));
        TestCase::assertTrue(str_contains($compact[0], ' fixable=5 fixableIgnored=2'), 'The compact summary line counts fixable issues.');
        TestCase::assertTrue(str_ends_with($compact[1], ' dup=4 at=/tmp/a.php:12 fixable=5'), 'Compact clusters give the first location and count fixable issues.');

        $unfixable = new PresentationResult('phpstan-agent-format', '2.4.1', 1, 0, [new IssueCluster('c1', 'syntax-error', null, 'root', 'repair', 1.0, [], [$issue], 0)], new TokenStats(5, 100, false));
        foreach ([new JsonAgentSerializer(), new ToonAgentSerializer(), new NdjsonAgentSerializer(), new MarkdownAgentSerializer(), new CompactTextAgentSerializer()] as $serializer) {
            TestCase::assertTrue(stripos($serializer->serialize($unfixable), 'fixable') === false, $serializer::class . ' must not mention fixability without a fixable issue.');
        }
        TestCase::assertTrue(!str_contains((new CompactTextAgentSerializer())->serialize($unfixable), ' at='), 'Compact clusters without a file have no location.');
    }

    private static function assertIdentifierDocsAreLinked(AgentIssue $issue): void
    {
        $url = 'https://phpstan.org/error-identifiers/{ruleIdentifier}';
        $report = static fn (?string $ruleIdentifier): PresentationResult => new PresentationResult('phpstan-agent-format', '2.4.1', 1, 0, [
            new IssueCluster('c1', 'same-rule-same-symbol', null, 'root', 'repair', 1.0, [], [$issue], 0),
            new IssueCluster('c2', 'same-rule-same-symbol', $ruleIdentifier, 'root', 'repair', 1.0, [], [$issue], 0),
        ], new TokenStats(5, 100, false));

        TestCase::assertSame($url, $report('method.notFound')->toArray()['identifierDocs'] ?? null, 'The report links the documentation of the identifiers.');
        foreach ([new JsonAgentSerializer(), new ToonAgentSerializer(), new NdjsonAgentSerializer(), new MarkdownAgentSerializer(), new CompactTextAgentSerializer()] as $serializer) {
            TestCase::assertSame(1, substr_count($serializer->serialize($report('method.notFound')), $url), $serializer::class . ' must link the identifier documentation once.');
            TestCase::assertTrue(!str_contains($serializer->serialize($report(null)), 'error-identifiers'), $serializer::class . ' must not link the documentation without an identifier.');
        }
    }
}
