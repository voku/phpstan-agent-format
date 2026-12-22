<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Integration;

use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class PhpstanCliTraitErrorIntegrationTest
{
    public static function run(): void
    {
        $root = dirname(__DIR__, 2);
        $traitFile = $root . '/tests/Fixture/TraitError.php';
        $userFile = $root . '/tests/Fixture/TraitErrorUser.php';
        $userClass = 'class Voku\PhpstanAgentFormat\Tests\Fixture\TraitErrorUser';
        $configPath = sys_get_temp_dir() . '/phpstan-agent-format-trait-' . sha1((string) microtime(true)) . '.neon';

        file_put_contents($configPath, implode("\n", [
            'includes:',
            '    - ' . $root . '/extension.neon',
            '',
            'parameters:',
            '    level: max',
            '    paths:',
            '        - ' . $traitFile,
            '        - ' . $userFile,
            '    agentFormat:',
            '        outputMode: json',
            '        includeRelatedDefinition: true',
            '',
        ]));

        try {
            [$agentJson, $agentExit] = TestCase::runPhpstan($root, $configPath, 'agent');
            [$phpstanJson, $jsonExit] = TestCase::runPhpstan($root, $configPath, 'json');

            TestCase::assertSame([1, 1], [$agentExit, $jsonExit], 'The trait error must fail PHPStan.');

            $importedJson = (new AgentErrorFormatter(['outputMode' => 'json', 'includeRelatedDefinition' => true]))->formatPhpstanJsonExport($phpstanJson);
            $line = (int) array_search("        return 'not an int';", explode("\n", (string) file_get_contents($traitFile)), true) + 1;

            // PHPStan's JSON has the class that uses the trait, but not its path.
            foreach ([[$agentJson, sprintf('Reported while analysing %s (%s).', $userClass, $userFile)], [$importedJson, sprintf('Reported while analysing %s.', $userClass)]] as [$json, $traitContext]) {
                /** @var array{
                 *   summary: array{totalIssues: int},
                 *   clusters: non-empty-list<array{
                 *     affectedFiles: list<string>,
                 *     representativeIssues: non-empty-list<array{
                 *       location: array{file: string, line: int},
                 *       snippet: array{lines: list<string>},
                 *       relatedDefinition: ?array{file: string, symbol: string},
                 *       contextTrace: array{hops: list<array{kind: string, summary: string, location: array{file: string, line: int}}>}
                 *     }>
                 *   }>
                 * } $decoded */
                $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                TestCase::assertSame(1, $decoded['summary']['totalIssues'], 'The fixture has one error.');

                $issue = $decoded['clusters'][0]['representativeIssues'][0];
                TestCase::assertSame(['file' => $traitFile, 'line' => $line], $issue['location'], 'An error in a trait is located in the trait file.');
                TestCase::assertSame([$traitFile . ':' . $line], $decoded['clusters'][0]['affectedFiles'], 'The trait file is the affected file.');
                TestCase::assertTrue(in_array("        return 'not an int';", $issue['snippet']['lines'], true), 'The snippet shows the line in the trait.');
                TestCase::assertSame($traitFile, $issue['relatedDefinition']['file'] ?? null, 'The related definition comes from the trait file.');

                $hops = array_values(array_filter($issue['contextTrace']['hops'], static fn (array $hop): bool => $hop['kind'] === 'trait-context'));
                TestCase::assertSame([$traitContext], array_column($hops, 'summary'), 'The trace names the class that uses the trait.');
                TestCase::assertSame(['file' => $traitFile, 'line' => $line], $hops[0]['location'], 'The trace must not combine the using file with a line of the trait.');
            }
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }
}
