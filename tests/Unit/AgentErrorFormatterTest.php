<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use HelgeSverre\Toon\Toon;
use InvalidArgumentException;
use JsonException;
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
        self::assertEveryTextFromOutsideIsRedacted();
        self::assertCutClustersAreCounted();
        self::assertTipsKeepTheirCharacters();
        self::assertIncompleteResultsAreMarked();
        self::assertUnprovenSuccessIsNoReport();
        self::assertFixableIssuesAreCounted();
        self::assertTheDocumentationIsNamedWhereNoHintIsGiven();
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

    private static function assertEveryTextFromOutsideIsRedacted(): void
    {
        $fixture = sys_get_temp_dir() . '/phpstan-agent-format-redaction-fixture-' . sha1((string) microtime(true)) . '.php';
        file_put_contents($fixture, <<<'PHP'
<?php

final class RedactionFixture
{
    public string $key_hunter2 = 'dsn:hunter2;b';

    public function key_hunter2(): int
    {
        return 1;
    }
}
PHP);

        $payload = [
            'files' => [
                $fixture => [
                    'messages' => [
                        [
                            'message' => "Parameter #1 \$login of function connect expects 'key=hunter2'|null, 'key=hunter2 b' given.",
                            'line' => 5,
                            'identifier' => 'argument.type',
                            'tip' => "Maybe you meant <fg=cyan>'key=hunter2'</>.",
                            'nodeLine' => 6,
                            'nodeType' => 'key=hunter2',
                        ],
                        // The function around the line is named in the report too.
                        ['message' => 'Another plain message.', 'line' => 9, 'identifier' => 'scope.rule'],
                        [
                            // Only the message says that the type is a password, so the type has to go with it.
                            'message' => "Parameter #1 \$password of function login expects int, 'hunter2' given.",
                            'line' => 25,
                            'identifier' => 'argument.type',
                        ],
                        [
                            'message' => 'A plain message.',
                            'line' => 45,
                            'identifier' => 'plain.rule',
                            'metadata' => ['className' => 'key=hunter2', 'typeOrigin' => 'key=hunter2', 'nested' => ['inferredType' => "'key=hunter2'"]],
                        ],
                    ],
                ],
            ],
            'errors' => ['Ignored error pattern key=hunter2 was not matched.'],
        ];

        try {
            foreach (['json', 'toon', 'ndjson', 'markdown', 'compact'] as $mode) {
                $config = ['outputMode' => $mode, 'includeDocblock' => true, 'tokenBudget' => 100000];
                $plain = (new AgentErrorFormatter(['agentFormat' => $config]))->formatPhpstanJsonExport($payload);
                $unmatched = (new AgentErrorFormatter(['agentFormat' => $config + ['redactPatterns' => ['(?i)no-such-text']]]))->formatPhpstanJsonExport($payload);
                $redacted = (new AgentErrorFormatter(['agentFormat' => $config + ['redactPatterns' => ["key=[^']+", 'key_\w+', "'dsn:[^']+'", '\$password\b.+']]]))->formatPhpstanJsonExport($payload);

                TestCase::assertSame($plain, $unmatched, 'Patterns without a match must not change the report: ' . $mode);
                TestCase::assertTrue(!str_contains($redacted, 'hunter2'), 'No text from outside may show the secret: ' . $mode);
                TestCase::assertTrue($mode === 'compact' || str_contains($redacted, $fixture . ':5'), 'File paths are not rewritten: ' . $mode);
                TestCase::assertTrue(str_contains($redacted, 'argument.type') && str_contains($redacted, 'plain.rule'), 'Rule identifiers are not rewritten: ' . $mode);
            }

            // The id is a hash. It must not allow to test guesses of the hidden text.
            $ids = [];
            foreach (['hunter2', 'hunter3'] as $secret) {
                /** @var array{clusters: list<array{representativeIssues: list<array{id: string}>}>} $decoded */
                $decoded = json_decode((new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'json', 'redactPatterns' => ['key=\w+']]]))
                    ->formatPhpstanJsonExport(['errors' => ['Error key=' . $secret]]), true, 512, JSON_THROW_ON_ERROR);
                $ids[] = $decoded['clusters'][0]['representativeIssues'][0]['id'];
            }
            TestCase::assertSame($ids[0], $ids[1], 'Issue ids must be computed from the redacted message.');
        } finally {
            unlink($fixture);
        }
    }

    private static function assertCutClustersAreCounted(): void
    {
        $messages = [];
        foreach ([[1, 'a.one'], [2, 'a.one'], [3, 'a.one'], [21, 'b.two'], [22, 'b.two'], [41, 'c.three']] as [$line, $identifier]) {
            $messages[] = ['message' => 'Broken.', 'line' => $line, 'identifier' => $identifier];
        }
        $payload = ['files' => ['/tmp/a.php' => ['messages' => $messages]], 'errors' => []];
        $render = static fn (string $mode, int $maxClusters, int $tokenBudget = 12000): string => (new AgentErrorFormatter([
            'agentFormat' => ['outputMode' => $mode, 'maxClusters' => $maxClusters, 'maxIssuesPerCluster' => 2, 'tokenBudget' => $tokenBudget],
        ]))->formatPhpstanJsonExport($payload);

        /** @var array{summary: array{totalIssues: int, clusters: int, suppressedDuplicates: int, omittedClusters: int, omittedIssues: int}, clusters: list<array{representativeIssues: list<mixed>}>} $decoded */
        $decoded = json_decode($render('json', 1), true, 512, JSON_THROW_ON_ERROR);
        $summary = $decoded['summary'];
        TestCase::assertSame(1, $summary['clusters'], 'maxClusters still limits the clusters.');
        TestCase::assertSame(2, $summary['omittedClusters'], 'The clusters over maxClusters are counted.');
        TestCase::assertSame(3, $summary['omittedIssues'], 'The issues of these clusters are counted.');
        TestCase::assertSame(
            $summary['totalIssues'],
            count($decoded['clusters'][0]['representativeIssues']) + $summary['suppressedDuplicates'] + $summary['omittedIssues'],
            'The shown, the suppressed and the omitted issues must add up to totalIssues.',
        );

        TestCase::assertTrue(str_contains(explode("\n", $render('ndjson', 1))[0], '"omittedClusters":2,"omittedIssues":3'), 'NDJSON shows the cut clusters in the summary line.');
        TestCase::assertTrue(str_contains($render('toon', 1), "\"[3]{lines,rule,message}:\n    \"1,2,3\",a.one,Broken.\n    \"21,22\",b.two,Broken.\n    41,c.three,Broken."), 'TOON lists all issues instead of cutting clusters.');
        TestCase::assertTrue(str_contains($render('markdown', 1), "\n- 1,2,3 `a.one` Broken.\n- 21,22 `b.two` Broken.\n- 41 `c.three` Broken.\n"), 'Markdown lists all issues instead of cutting clusters.');
        TestCase::assertTrue(str_starts_with($render('compact', 1), "phpstan-agent-format totalIssues=6 files=1\n"), 'Compact lists all issues instead of cutting clusters.');

        foreach (['json', 'toon', 'ndjson', 'markdown', 'compact'] as $mode) {
            TestCase::assertTrue(!str_contains($render($mode, 3), 'omitted'), 'A report with all clusters has no such counter: ' . $mode);
        }
    }

    private static function assertTipsKeepTheirCharacters(): void
    {
        foreach ([
            // The second byte of "Å" is a line break outside of UTF-8, and "„" and "…" share a byte with the bullet.
            'Class Åland not found.' => 'Class Åland not found.',
            '„Foo“ is deprecated' => '„Foo“ is deprecated.',
            "• … and more\r\n• Second" => '… and more.',
            "Learn more at <fg=cyan>https://phpstan.org</>\n - Second" => 'Second.',
        ] as $tip => $expected) {
            $report = (new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'json', 'tokenBudget' => 100000]]))->formatPhpstanJsonExport(
                ['files' => ['/tmp/tip.php' => ['messages' => [['message' => 'A plain message.', 'line' => 1, 'tip' => $tip]]]], 'errors' => []],
            );
            TestCase::assertTrue(str_contains($report, json_encode('PHPStan tip: ' . $expected, JSON_THROW_ON_ERROR)), sprintf('The report must contain the tip: %s', $tip));
        }
    }

    private static function assertIncompleteResultsAreMarked(): void
    {
        $crash = ['files' => [], 'errors' => ['Internal error: boom while analysing file /tmp/a.php']];
        $ordinary = ['files' => ['/tmp/a.php' => ['messages' => [['message' => 'Undefined variable: $a', 'line' => 1, 'identifier' => 'variable.undefined']]]], 'errors' => []];
        $step = 'PHPStan stopped early and hides all other errors';

        foreach (['json' => '"incomplete": true', 'toon' => 'incomplete: true', 'ndjson' => '"incomplete":true', 'markdown' => '- ' . $step, 'compact' => ' incomplete=true'] as $outputMode => $mark) {
            $formatter = new AgentErrorFormatter(['outputMode' => $outputMode]);
            $report = $formatter->formatPhpstanJsonExport($crash);
            TestCase::assertTrue(str_contains($report, $mark), $outputMode . ' must mark an incomplete result.');
            TestCase::assertTrue(str_contains($report, $step), $outputMode . ' must say what to do about it.');
            TestCase::assertTrue(!str_contains($report, 'omitted'), $outputMode . ' did not omit anything itself.');

            $complete = $formatter->formatPhpstanJsonExport($ordinary);
            TestCase::assertTrue(stripos($complete, 'incomplete') === false && !str_contains($complete, 'nextStep'), $outputMode . ' must not call a complete result incomplete.');
        }
    }

    private static function assertUnprovenSuccessIsNoReport(): void
    {
        foreach (['json', 'toon', 'ndjson', 'markdown', 'compact'] as $outputMode) {
            $formatter = new AgentErrorFormatter(['outputMode' => $outputMode]);
            foreach (['', '{}', '[]', '{"totals":{"errors":0,"file_errors":3},"files":{},"errors":[]}'] as $payload) {
                $report = null;
                try {
                    $report = $formatter->formatPhpstanJsonExport($payload);
                } catch (InvalidArgumentException|JsonException) {
                }
                TestCase::assertSame(null, $report, $outputMode . ' must not report success for: ' . $payload);
            }

            $clean = $formatter->formatPhpstanJsonExport('{"totals":{"errors":0,"file_errors":0},"files":[],"errors":[]}');
            TestCase::assertTrue($clean !== '', $outputMode . ' must report a clean run.');
        }
    }

    private static function assertFixableIssuesAreCounted(): void
    {
        $messages = [['message' => 'Undefined variable: $a', 'line' => 1, 'identifier' => 'variable.undefined']];
        foreach (range(1, 5) as $line) {
            $messages[] = ['message' => "Casting to int something that's already int.", 'line' => $line, 'identifier' => 'cast.useless', 'fixable' => true];
        }
        $payload = ['files' => ['/tmp/a.php' => ['messages' => $messages]], 'errors' => []];

        foreach (['json' => '"fixableIssues": 5', 'toon' => 'fixableIssues: 5', 'ndjson' => '"fixableIssues":5', 'markdown' => '--fix`: 5', 'compact' => ' fixable=5'] as $outputMode => $count) {
            foreach ([12000, 1] as $tokenBudget) {
                $report = (new AgentErrorFormatter(['outputMode' => $outputMode, 'tokenBudget' => $tokenBudget]))->formatPhpstanJsonExport($payload);
                TestCase::assertTrue(str_contains($report, $count), $outputMode . ' must count all fixable issues, also the ones it does not show.');
            }

            $output = new Output();
            $exitCode = (new AgentErrorFormatter(['outputMode' => $outputMode]))->formatErrors(new AnalysisResult([], [], [new stdClass(), new stdClass()]), $output);
            $ignored = str_replace(['fixableIssues', '--fix`', 'fixable=', '5'], ['fixableIgnoredIssues', '--fix-ignored`', 'fixableIgnored=', '2'], $count);
            TestCase::assertSame(0, $exitCode, 'Ignored errors do not fail a run.');
            TestCase::assertTrue(str_contains($output->buffer, $ignored), $outputMode . ' must count fixable ignored errors on a green run, too.');
            TestCase::assertTrue(!str_contains($output->buffer, $outputMode === 'markdown' ? '--fix`' : 'fixableIssues'), 'Ignored errors are not reported issues.');
        }

        $syntaxErrors = array_map(
            static fn (int $line): array => ['message' => 'Syntax error, unexpected T_STRING on line ' . $line, 'line' => $line, 'identifier' => 'phpstan.parse', 'ignorable' => false],
            [1, 2],
        );
        $payload = ['files' => ['/tmp/a.php' => ['messages' => [...$syntaxErrors, ...$messages]]], 'errors' => []];
        foreach (['json' => '"ignorable": false', 'ndjson' => '"ignorable":false'] as $outputMode => $mark) {
            $report = (new AgentErrorFormatter(['outputMode' => $outputMode, 'maxIssuesPerCluster' => 1]))->formatPhpstanJsonExport($payload);
            TestCase::assertSame(2, substr_count($report, $mark), $outputMode . ' must mark both issues that cannot be ignored, also the one without context.');
        }
    }

    private static function assertTheDocumentationIsNamedWhereNoHintIsGiven(): void
    {
        $docs = 'https://phpstan.org/error-identifiers/{ruleIdentifier}';
        foreach (['json', 'toon', 'ndjson', 'markdown', 'compact'] as $outputMode) {
            foreach (['variable.undefined' => 1, 'class.notFound' => 0, '' => 0] as $identifier => $expected) {
                $message = ['message' => 'Something is wrong.', 'line' => 1] + ($identifier !== '' ? ['identifier' => $identifier] : []);
                $report = (new AgentErrorFormatter(['outputMode' => $outputMode]))->formatPhpstanJsonExport(['files' => ['/tmp/a.php' => ['messages' => [$message]]], 'errors' => []]);
                TestCase::assertSame($expected, substr_count($report, $docs), sprintf('%s names the documentation once if "%s" has no hint.', $outputMode, $identifier));
            }
        }
    }
}
