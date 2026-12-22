<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use HelgeSverre\Toon\Toon;
use PHPStan\Command\AnalysisResult;
use PHPStan\Command\Output;
use stdClass;
use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class AgentErrorFormatterTest
{
    public static function run(): void
    {
        self::assertCleanRunsReturnZeroExitCode();
        self::assertJsonExportArrayPayloadSupportsAllOutputModes();
        self::assertDocblockAndRelatedDefinitionOptions();
        self::assertClustersBeyondTheLimitAreCounted();
        self::assertIncompleteResultsAreMarked();
        self::assertFixableIssuesAreCounted();
        self::assertTraitErrorsOfSeveralClassesShareACluster();
    }

    private static function assertCleanRunsReturnZeroExitCode(): void
    {
        $formatter = new AgentErrorFormatter([
            'agentFormat' => [
                'outputMode' => 'json',
            ],
        ]);
        $output = new Output();

        $exitCode = $formatter->formatErrors(new AnalysisResult([], []), $output);

        /** @var array{
         *   tool: string,
         *   phpstanVersion: string,
         *   summary: array{totalIssues: int, clusters: int, suppressedDuplicates: int},
         *   clusters: list<array<mixed>>
         * } $decoded
         */
        $decoded = json_decode($output->buffer, true, 512, JSON_THROW_ON_ERROR);

        TestCase::assertSame(0, $exitCode, 'Clean analysis results should return a zero exit code.');
        TestCase::assertSame('phpstan-agent-format', $decoded['tool'], 'Clean runs should still emit the standard tool name.');
        TestCase::assertSame(0, $decoded['summary']['totalIssues'], 'Clean runs should report zero issues.');
        TestCase::assertSame(0, $decoded['summary']['clusters'], 'Clean runs should report zero clusters.');
        TestCase::assertSame(0, count($decoded['clusters']), 'Clean runs should serialize an empty cluster list.');
    }

    private static function assertJsonExportArrayPayloadSupportsAllOutputModes(): void
    {
        $payload = [
            'files' => [
                '/tmp/a.php' => [
                    'messages' => [
                        [
                            'message' => 'Call to an undefined method Foo::bar().',
                            'line' => 12,
                            'identifier' => 'method.notFound',
                        ],
                    ],
                ],
            ],
            'errors' => [],
        ];

        $jsonFormatter = new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'json']]);
        /** @var array{
         *   summary: array{totalIssues: int},
         *   clusters: list<array{
         *     ruleIdentifier: ?string,
         *     affectedFiles: list<string>,
         *     representativeIssues: list<array{
         *       message: string,
         *       location: array{file: string, line: int}
         *     }>
         *   }>
         * } $jsonDecoded
         */
        $jsonDecoded = json_decode($jsonFormatter->formatPhpstanJsonExport($payload), true, 512, JSON_THROW_ON_ERROR);
        TestCase::assertSame(1, $jsonDecoded['summary']['totalIssues'], 'JSON export array payloads should still normalize into one issue.');
        TestCase::assertSame('/tmp/a.php:12', $jsonDecoded['clusters'][0]['affectedFiles'][0], 'JSON export array payloads should preserve path:line affected files.');
        TestCase::assertSame('/tmp/a.php', $jsonDecoded['clusters'][0]['representativeIssues'][0]['location']['file'], 'Representative issue locations should preserve the file path.');
        TestCase::assertSame(12, $jsonDecoded['clusters'][0]['representativeIssues'][0]['location']['line'], 'Representative issue locations should preserve the issue line.');

        /** @var array{tool: string, summary: array{totalIssues: int}} $toonDecoded */
        $toonDecoded = Toon::decode((new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'toon']]))->formatPhpstanJsonExport($payload));
        TestCase::assertSame('phpstan-agent-format', $toonDecoded['tool'], 'TOON mode should be selected from formatter output mode aliases.');
        TestCase::assertSame(1, $toonDecoded['summary']['totalIssues'], 'TOON mode should preserve the normalized issue count.');

        $ndjsonOutput = (new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'ndjson']]))->formatPhpstanJsonExport($payload);
        $ndjsonLines = explode("\n", trim($ndjsonOutput));
        TestCase::assertSame(2, count($ndjsonLines), 'NDJSON mode should emit one summary line and one cluster line.');
        /** @var array{summary: array{totalIssues: int}} $ndjsonSummary */
        $ndjsonSummary = json_decode($ndjsonLines[0], true, 512, JSON_THROW_ON_ERROR);
        /** @var array{cluster: array{affectedFiles: list<string>}} $ndjsonCluster */
        $ndjsonCluster = json_decode($ndjsonLines[1], true, 512, JSON_THROW_ON_ERROR);
        TestCase::assertSame(1, $ndjsonSummary['summary']['totalIssues'], 'NDJSON summary lines should preserve total issues.');
        TestCase::assertSame(['/tmp/a.php:12'], $ndjsonCluster['cluster']['affectedFiles'], 'NDJSON cluster lines should wrap the affected files payload.');

        $markdownOutput = (new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'markdown']]))->formatPhpstanJsonExport($payload);
        TestCase::assertTrue(str_contains($markdownOutput, '# PHPStan Agent Repair Envelope'), 'Markdown mode should emit the markdown envelope header.');
        TestCase::assertTrue(str_contains($markdownOutput, '- Rule: `method.notFound`'), 'Markdown mode should surface the rule identifier.');
        TestCase::assertTrue(str_contains($markdownOutput, '  - `/tmp/a.php:12` Call to an undefined method Foo::bar().'), 'Markdown mode should list issue locations using file:line references.');

        $compactOutput = (new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'compact']]))->formatPhpstanJsonExport($payload);
        TestCase::assertTrue(str_contains($compactOutput, 'phpstan-agent-format totalIssues=1 clusters=1 suppressed=0'), 'Compact mode should emit the summary line.');
        TestCase::assertTrue(str_contains($compactOutput, 'rule=method.notFound'), 'Compact mode should include cluster rule identifiers.');
    }

    private static function assertClustersBeyondTheLimitAreCounted(): void
    {
        $payload = [
            'files' => [
                '/tmp/a.php' => ['messages' => [
                    ['message' => 'Undefined variable: $a', 'line' => 1, 'identifier' => 'variable.undefined'],
                    ['message' => 'Undefined variable: $b', 'line' => 2, 'identifier' => 'variable.undefined'],
                    ['message' => 'Undefined variable: $c', 'line' => 3, 'identifier' => 'variable.undefined'],
                ]],
                '/tmp/b.php' => ['messages' => [
                    ['message' => 'Undefined variable: $a', 'line' => 1, 'identifier' => 'variable.undefined'],
                    ['message' => 'Undefined variable: $b', 'line' => 2, 'identifier' => 'variable.undefined'],
                    ['message' => 'Undefined variable: $c', 'line' => 3, 'identifier' => 'variable.undefined'],
                ]],
            ],
            'errors' => [],
        ];
        $format = static fn (string $outputMode, int $maxClusters, int $tokenBudget = 12000): string => (new AgentErrorFormatter([
            'outputMode' => $outputMode,
            'maxClusters' => $maxClusters,
            'maxIssuesPerCluster' => 2,
            'tokenBudget' => $tokenBudget,
        ]))->formatPhpstanJsonExport($payload);

        foreach ([12000, 1] as $tokenBudget) {
            /** @var array{summary: array{totalIssues: int, clusters: int, omittedClusters?: int, omittedIssues?: int}, clusters: list<array<mixed>>} $decoded */
            $decoded = json_decode($format('json', 1, $tokenBudget), true, 512, JSON_THROW_ON_ERROR);
            TestCase::assertSame(6, $decoded['summary']['totalIssues'], 'All issues are counted, whether their cluster is reported or not.');
            TestCase::assertSame(1, count($decoded['clusters']), 'maxClusters limits the reported clusters.');
            TestCase::assertSame(1, $decoded['summary']['clusters'], 'The summary keeps the number of reported clusters.');
            TestCase::assertSame(1, $decoded['summary']['omittedClusters'] ?? null, 'Clusters beyond maxClusters must be counted.');
            TestCase::assertSame(3, $decoded['summary']['omittedIssues'] ?? null, 'Issues of omitted clusters must be counted, with their duplicates.');
        }

        /** @var array{summary: array{omittedClusters?: int, omittedIssues?: int}} $toon */
        $toon = Toon::decode($format('toon', 1));
        TestCase::assertSame([1, 3], [$toon['summary']['omittedClusters'] ?? null, $toon['summary']['omittedIssues'] ?? null], 'TOON must show omitted clusters.');
        TestCase::assertTrue(str_contains(explode("\n", $format('ndjson', 1))[0], '"omittedClusters":1,"omittedIssues":3'), 'The NDJSON summary line must show omitted clusters.');
        TestCase::assertTrue(str_contains($format('markdown', 1), '- Omitted by `maxClusters`: 1 clusters with 3 issues'), 'Markdown must show omitted clusters.');
        TestCase::assertTrue(str_contains(explode("\n", $format('compact', 1))[0], ' omittedClusters=1 omittedIssues=3'), 'The compact summary line must show omitted clusters.');

        foreach (['json', 'toon', 'ndjson', 'markdown', 'compact'] as $outputMode) {
            TestCase::assertTrue(stripos($format($outputMode, 2), 'omitted') === false, $outputMode . ' must not mention omitted clusters when there are none.');
        }
    }

    private static function assertIncompleteResultsAreMarked(): void
    {
        $crash = ['files' => [], 'errors' => ['Internal error: boom while analysing file /tmp/a.php']];
        $format = static fn (string $outputMode): string => (new AgentErrorFormatter(['outputMode' => $outputMode]))->formatPhpstanJsonExport($crash);

        /** @var array{summary: array{incomplete?: bool}, clusters: list<array{affectedFiles: list<string>, representativeIssues: list<array{location: array{file: string}}>}>} $decoded */
        $decoded = json_decode($format('json'), true, 512, JSON_THROW_ON_ERROR);
        TestCase::assertSame(true, $decoded['summary']['incomplete'] ?? null, 'A crash makes the result incomplete.');
        TestCase::assertSame([], $decoded['clusters'][0]['affectedFiles'], 'The synthetic location is not an affected file.');
        TestCase::assertSame('unknown.php', $decoded['clusters'][0]['representativeIssues'][0]['location']['file'], 'The issue keeps its synthetic location.');

        /** @var array{summary: array{incomplete?: bool}} $toon */
        $toon = Toon::decode($format('toon'));
        TestCase::assertSame(true, $toon['summary']['incomplete'] ?? null, 'TOON must mark incomplete results.');
        TestCase::assertTrue(str_contains(explode("\n", $format('ndjson'))[0], '"incomplete":true'), 'The NDJSON summary line must mark incomplete results.');
        TestCase::assertTrue(str_contains($format('markdown'), '- Incomplete: '), 'Markdown must mark incomplete results.');
        TestCase::assertTrue(str_contains(explode("\n", $format('compact'))[0], ' incomplete=true'), 'The compact summary line must mark incomplete results.');

        $ordinary = ['files' => ['/tmp/a.php' => ['messages' => [['message' => 'Undefined variable: $a', 'line' => 1, 'identifier' => 'variable.undefined']]]], 'errors' => []];
        foreach (['json', 'toon', 'ndjson', 'markdown', 'compact'] as $outputMode) {
            TestCase::assertTrue(stripos((new AgentErrorFormatter(['outputMode' => $outputMode]))->formatPhpstanJsonExport($ordinary), 'incomplete') === false, $outputMode . ' must not call a complete result incomplete.');
        }
    }

    private static function assertFixableIssuesAreCounted(): void
    {
        $messages = [];
        foreach (range(1, 5) as $line) {
            $messages[] = ['message' => "Casting to int something that's already int.", 'line' => $line, 'identifier' => 'cast.useless', 'fixable' => true];
        }
        $messages[] = ['message' => 'Undefined variable: $a', 'line' => 1, 'identifier' => 'variable.undefined'];
        $payload = ['files' => ['/tmp/a.php' => ['messages' => $messages]], 'errors' => []];

        foreach ([12000, 1] as $tokenBudget) {
            /** @var array{summary: array{fixableIssues?: int}, clusters: list<array{ruleIdentifier: ?string, fixableCount?: int}>} $decoded */
            $decoded = json_decode((new AgentErrorFormatter(['outputMode' => 'json', 'tokenBudget' => $tokenBudget]))->formatPhpstanJsonExport($payload), true, 512, JSON_THROW_ON_ERROR);
            TestCase::assertSame(5, $decoded['summary']['fixableIssues'] ?? null, 'Suppressed fixable issues count, too.');
            TestCase::assertSame(['cast.useless' => 5], array_column($decoded['clusters'], 'fixableCount', 'ruleIdentifier'), 'Only the cluster with fixable issues has a count.');
        }

        $output = new Output();
        $exitCode = (new AgentErrorFormatter(['outputMode' => 'json']))->formatErrors(new AnalysisResult([], [], null, [new stdClass(), new stdClass()]), $output);
        /** @var array{summary: array<string, mixed>} $decoded */
        $decoded = json_decode($output->buffer, true, 512, JSON_THROW_ON_ERROR);
        TestCase::assertSame([0, 2], [$exitCode, $decoded['summary']['fixableIgnoredIssues'] ?? null], 'Fixable ignored errors are counted on a green run, too.');
        TestCase::assertTrue(!array_key_exists('fixableIssues', $decoded['summary']), 'Ignored errors are not reported issues.');
        TestCase::assertTrue(!str_contains($output->buffer, 'identifierDocs'), 'A green run needs no identifier documentation.');
    }

    private static function assertTraitErrorsOfSeveralClassesShareACluster(): void
    {
        $files = [];
        foreach (range(1, 35) as $number) {
            $files[sprintf('/tmp/T.php (in context of class User%d)', $number)] = ['messages' => [
                ['message' => sprintf('Method User%d::broken() should return int but returns string.', $number), 'line' => 14, 'identifier' => 'return.type'],
            ]];
        }

        /** @var array{summary: array{totalIssues: int, clusters: int, suppressedDuplicates: int, omittedClusters?: int}, clusters: list<array{affectedFiles: list<string>}>} $decoded */
        $decoded = json_decode((new AgentErrorFormatter(['outputMode' => 'json']))->formatPhpstanJsonExport(['files' => $files, 'errors' => []]), true, 512, JSON_THROW_ON_ERROR);
        TestCase::assertSame([35, 1, 32], [$decoded['summary']['totalIssues'], $decoded['summary']['clusters'], $decoded['summary']['suppressedDuplicates']], 'One error in a trait must not use up maxClusters.');
        TestCase::assertSame(['/tmp/T.php:14'], $decoded['clusters'][0]['affectedFiles'], 'The trait is the only place to repair.');
    }

    private static function assertDocblockAndRelatedDefinitionOptions(): void
    {
        $fixture = sys_get_temp_dir() . '/phpstan-agent-format-context-fixture-' . sha1((string) microtime(true)) . '.php';
        file_put_contents($fixture, <<<'PHP'
<?php

/** Builds a verified recipient email address. api_key = function-secret */
#[ContextFixtureAttribute('function')]
function contextFixtureFunction(): string
{
    return 'root@example.com';
}

/**
 * Sends an email to a verified recipient.
 * api_key = super-secret
 */
#[ContextFixtureAttribute('class secret = class-secret')]
final class ContextFixtureMailer
{
    /**
     * The default verified recipient.
     * secret = property-secret
     */
    #[ContextFixtureAttribute('property')]
    public string $email = 'secret = property-secret';

    /**
     * Sends a message body.
     * password = method-secret
     */
    #[ContextFixtureAttribute('method')]
    public function send(#[ContextFixtureAttribute('parameter')] string $email): void
    {
    }
}
PHP);

        try {
            $fixtureLines = file($fixture, FILE_IGNORE_NEW_LINES);
            if (!is_array($fixtureLines)) {
                throw new \RuntimeException('Context fixture should be readable.');
            }
            $lineOf = static function (string $needle) use ($fixtureLines): int {
                foreach ($fixtureLines as $index => $line) {
                    if (str_contains($line, $needle)) {
                        return $index + 1;
                    }
                }

                return 1;
            };

            $payload = [
                'files' => [
                    $fixture => [
                        'messages' => [
                            [
                                'message' => 'Parameter #1 $email of method ContextFixtureMailer::send() expects string, string|null given.',
                                'line' => $lineOf('public function send'),
                                'identifier' => 'argument.type',
                                'metadata' => [
                                    'className' => 'ContextFixtureMailer',
                                    'methodName' => 'send',
                                    'parameterName' => 'email',
                                ],
                            ],
                            [
                                'message' => 'Property ContextFixtureMailer::$email type has no value type specified in iterable type array.',
                                'line' => $lineOf('public string $email'),
                                'identifier' => 'missingType.iterableValue',
                                'metadata' => [
                                    'className' => 'ContextFixtureMailer',
                                    'propertyName' => 'email',
                                ],
                            ],
                            [
                                'message' => 'Function contextFixtureFunction() should return string but returns int.',
                                'line' => $lineOf('function contextFixtureFunction'),
                                'identifier' => 'return.type',
                                'metadata' => [
                                    'functionName' => 'contextFixtureFunction',
                                ],
                            ],
                            [
                                'message' => 'Class ContextFixtureMailer has an invalid PHPDoc tag.',
                                'line' => $lineOf('final class ContextFixtureMailer'),
                                'identifier' => 'phpDoc.parseError',
                                'metadata' => [
                                    'className' => 'ContextFixtureMailer',
                                ],
                            ],
                        ],
                    ],
                ],
                'errors' => [],
            ];

            $disabled = new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'json', 'includeDocblock' => false, 'includeRelatedDefinition' => false]]);
            /** @var array{clusters:list<array{representativeIssues:list<array<string,mixed>>}>} $disabledDecoded */
            $disabledDecoded = json_decode($disabled->formatPhpstanJsonExport($payload), true, 512, JSON_THROW_ON_ERROR);
            $disabledIssue = $disabledDecoded['clusters'][0]['representativeIssues'][0];
            TestCase::assertTrue(!array_key_exists('docblock', $disabledIssue), 'Disabled docblock option should preserve the existing issue schema.');
            TestCase::assertTrue(!array_key_exists('relatedDefinition', $disabledIssue), 'Disabled related definition option should preserve the existing issue schema.');

            $enabled = new AgentErrorFormatter([
                'agentFormat' => [
                    'outputMode' => 'json',
                    'includeDocblock' => true,
                    'includeRelatedDefinition' => true,
                    'redactPatterns' => ['(?i)api[_-]?key\s*=\s*.+', '(?i)secret\s*=\s*.+', '(?i)password\s*=\s*.+'],
                ],
            ]);
            /** @var array{clusters:list<array{representativeIssues:list<array<string,mixed>>}>} $enabledDecoded */
            $enabledDecoded = json_decode($enabled->formatPhpstanJsonExport($payload), true, 512, JSON_THROW_ON_ERROR);
            $issues = [];
            foreach ($enabledDecoded['clusters'] as $cluster) {
                foreach ($cluster['representativeIssues'] as $issue) {
                    $issues[] = $issue;
                }
            }

            TestCase::assertSame(4, count($issues), 'Context options should keep all representative issues valid.');
            $joined = json_encode($issues, JSON_THROW_ON_ERROR);
            TestCase::assertTrue(str_contains($joined, 'Sends a message body.'), 'Method issues should include the nearest method docblock.');
            TestCase::assertTrue(str_contains($joined, 'The default verified recipient.'), 'Property issues should include the nearest property docblock.');
            TestCase::assertTrue(str_contains($joined, 'Builds a verified recipient email address.'), 'Function issues should include single-line function docblocks.');
            TestCase::assertTrue(str_contains($joined, 'Sends an email to a verified recipient.'), 'Class issues should include the nearest class docblock.');
            TestCase::assertTrue(str_contains($joined, '[REDACTED]'), 'Docblocks, attributes, and related snippets should use configured redaction patterns.');
            TestCase::assertTrue(!str_contains($joined, 'method-secret'), 'Redaction should remove method docblock secrets.');
            TestCase::assertTrue(!str_contains($joined, 'property-secret'), 'Redaction should remove property docblock secrets.');
            TestCase::assertTrue(!str_contains($joined, 'class-secret'), 'Redaction should remove attribute secrets.');
            TestCase::assertTrue(str_contains($joined, 'ContextFixtureAttribute'), 'Related definitions should expose parser-derived attributes.');
            TestCase::assertTrue(str_contains($joined, 'param $email: ContextFixtureAttribute'), 'Method related definitions should expose parser-derived parameter attributes.');

            $methodDefinitionFound = false;
            $propertyDefinitionFound = false;
            $functionDefinitionFound = false;
            $classDefinitionFound = false;
            foreach ($issues as $issue) {
                /** @var array{kind:string,symbol:string,line:int,endLine:int|null,snippet:list<string>}|null $definition */
                $definition = $issue['relatedDefinition'];
                if ($definition !== null && $definition['kind'] === 'method' && str_contains($definition['snippet'][0], 'public function send(')) {
                    TestCase::assertSame($lineOf("#[ContextFixtureAttribute('method')]"), $definition['line'], 'Related method definitions should expose the parser start line including attributes.');
                    TestCase::assertTrue($definition['endLine'] !== null && $definition['endLine'] > $definition['line'], 'Related method definitions should expose the parser end line for sed ranges.');
                    $methodDefinitionFound = true;
                }
                if ($definition !== null && $definition['kind'] === 'property' && str_contains($definition['snippet'][0], 'public string $email')) {
                    TestCase::assertSame($lineOf("#[ContextFixtureAttribute('property')]"), $definition['line'], 'Related property definitions should expose the parser start line including attributes.');
                    TestCase::assertTrue($definition['endLine'] !== null && $definition['endLine'] >= $definition['line'], 'Related property definitions should expose the parser end line for sed ranges.');
                    $propertyDefinitionFound = true;
                }
                if ($definition !== null && $definition['kind'] === 'function' && str_contains($definition['snippet'][0], 'function contextFixtureFunction(): string')) {
                    TestCase::assertSame($lineOf("#[ContextFixtureAttribute('function')]"), $definition['line'], 'Related function definitions should expose the parser start line including attributes.');
                    TestCase::assertTrue($definition['endLine'] !== null && $definition['endLine'] > $definition['line'], 'Related function definitions should expose the parser end line for sed ranges.');
                    $functionDefinitionFound = true;
                }
                if ($definition !== null && $definition['kind'] === 'class' && $definition['symbol'] === 'ContextFixtureMailer') {
                    TestCase::assertSame($lineOf("#[ContextFixtureAttribute('class secret = class-secret')]"), $definition['line'], 'Related class definitions should expose the parser start line including attributes.');
                    TestCase::assertTrue($definition['endLine'] !== null && $definition['endLine'] > $definition['line'], 'Related class definitions should expose the parser end line for sed ranges.');
                    $classDefinitionFound = true;
                }
            }

            TestCase::assertTrue($methodDefinitionFound, 'Related definitions should include compact method signatures.');
            TestCase::assertTrue($propertyDefinitionFound, 'Related definitions should include compact property declarations.');
            TestCase::assertTrue($functionDefinitionFound, 'Related definitions should include compact function signatures.');
            TestCase::assertTrue($classDefinitionFound, 'Related definitions should include compact class declarations.');
        } finally {
            if (is_file($fixture)) {
                unlink($fixture);
            }
        }
    }

}
