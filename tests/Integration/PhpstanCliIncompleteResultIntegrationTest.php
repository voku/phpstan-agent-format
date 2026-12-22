<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Integration;

use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

/**
 * PHPStan passes nothing but the severe errors to the formatter and says so on stderr only.
 */
final class PhpstanCliIncompleteResultIntegrationTest
{
    public static function run(): void
    {
        $root = dirname(__DIR__, 2);
        $dir = sys_get_temp_dir() . '/phpstan-agent-format-incomplete-' . sha1((string) microtime(true));
        mkdir($dir);

        try {
            // Not a fixture file, because tests/lint.php checks those.
            file_put_contents($dir . '/Broken.php', "<?php\n\nfunction broken(): int\n{\n    return 1\n}\n");

            self::assertSyntaxErrorIsMarked($root, $dir);
            self::assertCrashIsMarked($root, $dir);
            self::assertInvalidIgnoreEntryIsMarked($root, $dir);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    private static function assertSyntaxErrorIsMarked(string $root, string $dir): void
    {
        foreach (self::reports($root, $dir . '/syntax.neon', [$dir . '/Broken.php', $root . '/tests/Fixture/GenericReturn.php']) as $label => $report) {
            TestCase::assertSame(1, $report['summary']['totalIssues'], $label . ': PHPStan hides the error of the other file.');
            TestCase::assertSame(true, $report['summary']['incomplete'] ?? null, $label . ': a syntax error makes the result incomplete.');

            $cluster = $report['clusters'][0];
            TestCase::assertSame('syntax-error', $cluster['kind'], $label . ': a syntax error has its own kind.');
            TestCase::assertSame('phpstan.parse', $cluster['ruleIdentifier'], $label . ': the identifier is kept.');
            TestCase::assertTrue(str_starts_with($cluster['repairStrategySummary'], 'Fix the PHP syntax first'), $label . ': the syntax comes first.');
            TestCase::assertSame([$dir . '/Broken.php:6'], $cluster['affectedFiles'], $label . ': a syntax error has a file.');
        }
    }

    private static function assertCrashIsMarked(string $root, string $dir): void
    {
        foreach (self::reports($root, $dir . '/crash.neon', [$root . '/tests/Fixture/GenericReturn.php'], $root . '/tests/Fixture/CrashingRule.php') as $label => $report) {
            TestCase::assertSame(1, $report['summary']['totalIssues'], $label . ': PHPStan hides the other errors.');
            TestCase::assertSame(true, $report['summary']['incomplete'] ?? null, $label . ': a crash makes the result incomplete.');

            $cluster = $report['clusters'][0];
            TestCase::assertSame('phpstan-internal-error', $cluster['kind'], $label . ': a crash has its own kind.');
            TestCase::assertTrue(str_starts_with($cluster['repairStrategySummary'], 'Do not change application code'), $label . ': a crash is not repaired in the application.');
            TestCase::assertSame([], $cluster['affectedFiles'], $label . ': the synthetic location is not an affected file.');
        }
    }

    private static function assertInvalidIgnoreEntryIsMarked(string $root, string $dir): void
    {
        $fixture = $root . '/tests/Fixture/GenericReturn.php';
        foreach (self::reports($root, $dir . '/ignore.neon', [$fixture], ignoredPath: $fixture) as $label => $report) {
            TestCase::assertSame(1, $report['summary']['totalIssues'], $label . ': PHPStan does not analyse the file.');
            TestCase::assertSame(true, $report['summary']['incomplete'] ?? null, $label . ': an invalid ignoreErrors entry makes the result incomplete.');
            TestCase::assertSame('Fix the cause that the message names.', $report['clusters'][0]['repairStrategySummary'], $label . ': the error has no identifier to look up.');
        }
    }

    /**
     * @param list<string> $paths
     * @param ?string $ignoredPath adds an ignoreErrors entry that has nothing but this path
     * @return array<string, array{
     *   summary: array{totalIssues: int, incomplete?: bool},
     *   clusters: non-empty-list<array{kind: string, ruleIdentifier: ?string, repairStrategySummary: string, affectedFiles: list<string>}>
     * }>
     */
    private static function reports(string $root, string $configPath, array $paths, ?string $rulePath = null, ?string $ignoredPath = null): array
    {
        file_put_contents($configPath, implode("\n", [
            'includes:',
            '    - ' . $root . '/extension.neon',
            '',
            'parameters:',
            '    level: max',
            '    paths:',
            ...array_map(static fn (string $path): string => '        - ' . $path, $paths),
            ...($rulePath !== null ? ['    bootstrapFiles:', '        - ' . $rulePath] : []),
            ...($ignoredPath !== null ? ['    ignoreErrors:', '        -', '            path: ' . $ignoredPath] : []),
            '    agentFormat:',
            '        outputMode: json',
            ...($rulePath !== null ? ['rules:', '    - Voku\PhpstanAgentFormat\Tests\Fixture\CrashingRule'] : []),
            '',
        ]));

        [$agentJson, $agentExit] = TestCase::runPhpstan($root, $configPath, 'agent', withStderr: false);
        [$phpstanJson, $jsonExit] = TestCase::runPhpstan($root, $configPath, 'json', withStderr: false);
        TestCase::assertSame([1, 1], [$agentExit, $jsonExit], 'A severe error must fail PHPStan.');

        $reports = [];
        foreach (['agent' => $agentJson, 'imported JSON' => (new AgentErrorFormatter(['outputMode' => 'json']))->formatPhpstanJsonExport($phpstanJson)] as $label => $json) {
            /** @var array{
             *   summary: array{totalIssues: int, incomplete?: bool},
             *   clusters: non-empty-list<array{kind: string, ruleIdentifier: ?string, repairStrategySummary: string, affectedFiles: list<string>}>
             * } $report */
            $report = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $reports[$label] = $report;
        }

        return $reports;
    }
}
