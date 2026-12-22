<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Integration;

use Composer\InstalledVersions;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class PhpstanCliIdentifierFamiliesIntegrationTest
{
    public static function run(): void
    {
        $root = dirname(__DIR__, 2);
        $configPath = sys_get_temp_dir() . '/phpstan-agent-format-families-' . sha1((string) microtime(true)) . '.neon';
        file_put_contents($configPath, implode("\n", [
            'includes:',
            '    - phar://phpstan.phar/conf/bleedingEdge.neon',
            '    - ' . $root . '/extension.neon',
            '',
            'parameters:',
            '    level: max',
            '    paths:',
            '        - ' . $root . '/tests/Fixture/IdentifierFamilies.php',
            '    checkMissingOverrideMethodAttribute: true',
            '    exceptions:',
            '        check:',
            '            tooWideThrowType: true',
            '    agentFormat:',
            '        outputMode: json',
            '        tokenBudget: 100000',
            '',
        ]));

        try {
            [$output, $exitCode] = TestCase::runPhpstan($root, $configPath, 'agent');
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }

        TestCase::assertSame(1, $exitCode, 'The fixture must fail PHPStan.');

        /** @var array{clusters: list<array{kind: string, ruleIdentifier: ?string, repairStrategySummary: string}>} $decoded */
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $expected = [
            'method.missingOverride' => 'missing-override-attribute',
            'return.unusedType' => 'too-wide-type',
            'impure.echo' => 'purity-contract',
            'function.resultUnused' => 'dead-code',
            'return.missing' => 'missing-return',
            'throws.unusedType' => 'throws-contract',
            'function.notFound' => 'unresolvable-symbol',
            'phpstan.dumpType' => 'debug-output',
        ];
        // These rules came with the bleeding edge of later versions; the CI lanes run 2.1.50 and 2.3.5.
        if (version_compare(InstalledVersions::getPrettyVersion('phpstan/phpstan') ?? '0.0.0', '2.3.5', '>=')) {
            $expected['assign.overwritten'] = 'dead-code';
            $expected['method.unusedParameter'] = 'dead-code';
        }

        $kinds = array_column($decoded['clusters'], 'kind', 'ruleIdentifier');
        ksort($expected);
        ksort($kinds);
        TestCase::assertSame($expected, $kinds, 'Every identifier family must get its own kind.');

        foreach ($decoded['clusters'] as $cluster) {
            TestCase::assertTrue(!str_contains($cluster['repairStrategySummary'], 'inferred and expected types'), 'No type advice for ' . $cluster['ruleIdentifier']);
        }
    }
}
