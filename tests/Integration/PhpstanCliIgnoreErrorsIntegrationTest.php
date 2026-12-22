<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Integration;

use Composer\InstalledVersions;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class PhpstanCliIgnoreErrorsIntegrationTest
{
    public static function run(): void
    {
        $root = dirname(__DIR__, 2);
        $fixture = $root . '/tests/Fixture/IgnoreErrors/IgnoreErrors.php';
        $configPath = sys_get_temp_dir() . '/phpstan-agent-format-ignore-' . sha1((string) microtime(true)) . '.neon';
        $config = [
            'includes:',
            '    - ' . $root . '/extension.neon',
            '',
            'parameters:',
            '    level: max',
            '    paths:',
            // Older PHPStan versions report entries without a path only when a directory is analysed.
            '        - ' . dirname($fixture),
            '    reportIgnoresWithoutComments: true',
            '    agentFormat:',
            '        outputMode: json',
            '        maxIssuesPerCluster: 10',
            '    ignoreErrors:',
            "        - '#global pattern#'",
            '        -',
            "            message: '#path pattern#'",
            '            path: ' . $fixture,
            '        -',
            "            message: '#ignoreCountFixture\\(\\) should return int but returns#'",
            '            path: ' . $fixture,
            '            count: 1',
            '',
        ];
        file_put_contents($configPath, implode("\n", $config));

        try {
            [$output, $exitCode] = TestCase::runPhpstan($root, $configPath, 'agent');
            TestCase::assertSame(1, $exitCode, 'Ignore problems must fail PHPStan.');

            /** @var array{
             *   clusters: list<array{
             *     kind: string,
             *     representativeIssues: list<array{
             *       message: string,
             *       ruleIdentifier: ?string,
             *       location: array{file: string, line: int},
             *       symbolContext: array{expectedType: ?string, inferredType: ?string},
             *       repairStrategySummary: string,
             *       fixable?: bool
             *     }>
             *   }>
             * } $decoded */
            $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

            // PHPStan 2.3.5 made removable ignores fixable and locates entries without a path in the config file.
            $fixable = version_compare(InstalledVersions::getPrettyVersion('phpstan/phpstan') ?? '0.0.0', '2.3.5', '>=');
            $globalLine = array_search("        - '#global pattern#'", $config, true) + 1;
            $expected = [
                'Ignored error pattern #global pattern# ' => ['stale-ignore-noise', 'Remove the entry from the PHPStan config', $fixable, $fixable ? $configPath : 'unknown.php', $fixable ? $globalLine : 1],
                'Ignored error pattern #path pattern# ' => ['stale-ignore-noise', 'Remove the entry from the PHPStan config', $fixable, $fixture, null],
                'Ignored error pattern #ignoreCountFixture' => ['stale-ignore-noise', 'fix the new errors instead of raising count', false, $fixture, null],
                'No error with identifier return.type is reported on line ' => ['stale-ignore-noise', 'Remove the comment', $fixable, $fixture, null],
                'Ignoring all errors on a line is not allowed.' => ['invalid-ignore-comment', 'Replace it with @phpstan-ignore', false, $fixture, null],
                'Ignore with identifier return.type has no comment.' => ['invalid-ignore-comment', 'Add the reason in parentheses', false, $fixture, null],
            ];

            foreach ($expected as $message => [$kind, $repairStrategy, $isFixable, $file, $line]) {
                $found = 0;
                foreach ($decoded['clusters'] as $cluster) {
                    foreach ($cluster['representativeIssues'] as $issue) {
                        if (!str_starts_with($issue['message'], $message)) {
                            continue;
                        }

                        ++$found;
                        TestCase::assertSame($kind, $cluster['kind'], 'Unexpected cluster kind for ' . $issue['message']);
                        TestCase::assertTrue(str_contains($issue['repairStrategySummary'], $repairStrategy), sprintf('Unexpected repair strategy for "%s": %s', $issue['message'], $issue['repairStrategySummary']));
                        TestCase::assertSame($isFixable, ($issue['fixable'] ?? false), 'Unexpected fixability for ' . $issue['message']);
                        TestCase::assertSame($file, $issue['location']['file'], 'Unexpected file for ' . $issue['message']);
                        TestCase::assertSame($line ?? $issue['location']['line'], $issue['location']['line'], 'Unexpected line for ' . $issue['message']);
                        TestCase::assertSame([null, null], [$issue['symbolContext']['expectedType'], $issue['symbolContext']['inferredType']], 'The ignored message must not yield types for ' . $issue['message']);
                    }
                }
                TestCase::assertSame(1, $found, 'The report should contain one issue that starts with: ' . $message);
            }
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }
}
