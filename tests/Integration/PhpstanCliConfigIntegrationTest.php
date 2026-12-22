<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Integration;

use HelgeSverre\Toon\Toon;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class PhpstanCliConfigIntegrationTest
{
    public static function run(): void
    {
        self::assertCleanRunWithEmptyConfigBlock();
        self::assertPartialConfigTriggersReduction();
        self::assertDynamicConstantNamesDoNotBreakFormatter();
        self::assertInvalidRedactPatternFailsLoudly();
    }

    private static function assertInvalidRedactPatternFailsLoudly(): void
    {
        $root = dirname(__DIR__, 2);
        $configPath = sys_get_temp_dir() . '/phpstan-agent-format-redact-' . sha1((string) microtime(true)) . '.neon';

        // Green run on purpose: a misconfiguration must not hide until the first issue.
        $config = implode("\n", [
            'includes:',
            '    - ' . $root . '/extension.neon',
            '',
            'parameters:',
            '    level: max',
            '    paths:',
            '        - ' . $root . '/tests/Fixture/CleanRun.php',
            '    agentFormat:',
            '        redactPatterns:',
            "            - '(api_key'",
            '',
        ]);

        file_put_contents($configPath, $config);

        try {
            [$output, $exitCode] = TestCase::runPhpstan($root, $configPath, 'agent');

            TestCase::assertTrue($exitCode !== 0, 'An invalid redact pattern must not pass silently.');
            TestCase::assertTrue(str_contains($output, 'agentFormat.redactPatterns contains an invalid regex: (api_key'), 'The error must name the pattern.');
            TestCase::assertTrue(!str_contains($output, 'totalIssues'), 'No report may be written with a redaction that cannot work.');
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }

    private static function assertCleanRunWithEmptyConfigBlock(): void
    {
        $root = dirname(__DIR__, 2);
        $configPath = sys_get_temp_dir() . '/phpstan-agent-format-clean-' . sha1((string) microtime(true)) . '.neon';

        $config = implode("\n", [
            'includes:',
            '    - ' . $root . '/extension.neon',
            '',
            'parameters:',
            '    level: max',
            '    paths:',
            '        - ' . $root . '/tests/Fixture/CleanRun.php',
            '    agentFormat: {}',
            '',
        ]);

        file_put_contents($configPath, $config);

        try {
            [$output, $exitCode] = TestCase::runPhpstan($root, $configPath, 'agent');

            TestCase::assertSame(0, $exitCode, 'Clean fixtures should keep the CLI exit code at zero.');

             /** @var array{
              *   tool: string,
              *   summary: array{
              *     totalIssues: int,
              *     clusters: int,
             *     suppressedDuplicates: int,
             *     tokenStats: array{estimatedTokens: int, tokenBudget: int, wasReduced: bool}
             *   },
             *   clusters: list<array<mixed>>
             * } $decoded */
            $decoded = Toon::decode($output);

            TestCase::assertSame('phpstan-agent-format', $decoded['tool'], 'Clean runs should still emit the standard tool envelope.');
            TestCase::assertSame(0, $decoded['summary']['totalIssues'], 'Clean runs should report zero issues.');
            TestCase::assertSame(0, $decoded['summary']['clusters'], 'Clean runs should report zero clusters.');
            TestCase::assertSame(0, count($decoded['clusters']), 'Clean runs should emit an empty cluster list.');
            TestCase::assertSame(12000, $decoded['summary']['tokenStats']['tokenBudget'], 'Empty config blocks should fall back to the default token budget.');
            TestCase::assertTrue($decoded['summary']['tokenStats']['wasReduced'] === false, 'Clean runs should not be marked as reduced.');
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }

    private static function assertPartialConfigTriggersReduction(): void
    {
        $root = dirname(__DIR__, 2);
        $configPath = sys_get_temp_dir() . '/phpstan-agent-format-reduced-' . sha1((string) microtime(true)) . '.neon';

        $config = implode("\n", [
            'includes:',
            '    - ' . $root . '/extension.neon',
            '',
            'parameters:',
            '    level: max',
            '    paths:',
            '        - ' . $root . '/tests/Fixture/DuplicateUndefinedMethod.php',
            '    agentFormat:',
            '        tokenBudget: 1',
            '',
        ]);

        file_put_contents($configPath, $config);

        try {
            [$output, $exitCode] = TestCase::runPhpstan($root, $configPath, 'agent');

            TestCase::assertSame(1, $exitCode, 'Reduced-output fixtures should still fail PHPStan analysis.');

            /** @var array{
             *   summary: array{
             *     totalIssues: int,
             *     suppressedDuplicates: int,
             *     tokenStats: array{estimatedTokens: int, tokenBudget: int, wasReduced: bool}
             *   },
             *   clusters: list<array{
             *     representativeIssues: list<array<mixed>>,
             *     suppressedDuplicateCount: int
             *   }>
             * } $decoded */
            $decoded = Toon::decode($output);

            TestCase::assertSame(2, $decoded['summary']['totalIssues'], 'Duplicate fixture should still count both raw issues.');
            TestCase::assertSame(1, $decoded['summary']['suppressedDuplicates'], 'Token reduction should suppress the extra representative issue.');
            TestCase::assertSame(1, $decoded['summary']['tokenStats']['tokenBudget'], 'Partial config should preserve explicitly provided values.');
            TestCase::assertTrue($decoded['summary']['tokenStats']['wasReduced'], 'Tiny token budgets should trigger deterministic reduction.');
            TestCase::assertSame(1, count($decoded['clusters']), 'Duplicate fixture should collapse to a single cluster.');
            TestCase::assertSame(1, count($decoded['clusters'][0]['representativeIssues']), 'Reduced output should keep only one representative issue.');
            TestCase::assertSame(1, $decoded['clusters'][0]['suppressedDuplicateCount'], 'Reduced output should record the suppressed duplicate.');
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }

    private static function assertDynamicConstantNamesDoNotBreakFormatter(): void
    {
        $root = dirname(__DIR__, 2);
        $configPath = sys_get_temp_dir() . '/phpstan-agent-format-unrelated-' . sha1((string) microtime(true)) . '.neon';

        $config = implode("\n", [
            'includes:',
            '    - ' . $root . '/extension.neon',
            '',
            'parameters:',
            '    level: max',
            '    paths:',
            '        - ' . $root . '/tests/Fixture/CleanRun.php',
            '    dynamicConstantNames:',
            '        - MissingExtensionProbe::VALUE',
            '    agentFormat: {}',
            '',
        ]);

        file_put_contents($configPath, $config);

        try {
            [$output, $exitCode] = TestCase::runPhpstan($root, $configPath, 'agent');

            TestCase::assertSame(0, $exitCode, 'Dynamic constant names must not break the agent formatter.');

            /** @var array{
             *   summary: array{totalIssues: int}
             * } $decoded */
            $decoded = Toon::decode($output);

            TestCase::assertSame(0, $decoded['summary']['totalIssues'], 'Dynamic constant names must not change clean-run results.');
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }
}
