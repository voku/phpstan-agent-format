<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use HelgeSverre\Toon\Toon;
use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

/**
 * TOON, markdown and compact are read by a model: everything needed for a fix, nothing it has to pay for twice.
 */
final class LeanReportTest
{
    public static function run(): void
    {
        $root = dirname(__DIR__, 2);
        $fixture = $root . '/tests/Fixture/UndefinedMethods.php';
        $tip = "Because the type is coming from a PHPDoc, you can turn off this check by setting <fg=cyan>treatPhpDocTypesAsCertain: false</> in your <fg=cyan>%configurationFile%</>.";
        $payload = [
            'totals' => ['errors' => 0, 'file_errors' => 3],
            'files' => [$fixture => ['errors' => 3, 'messages' => [
                ['message' => 'Call to an undefined method Foo::first().', 'line' => 11, 'ignorable' => true, 'identifier' => 'method.notFound', 'tip' => $tip],
                ['message' => 'Call to an undefined method Foo::second().', 'line' => 12, 'ignorable' => true, 'identifier' => 'method.notFound', 'tip' => $tip],
            ]], '/elsewhere/Missing.php' => ['errors' => 1, 'messages' => [
                ['message' => 'Function foo() has no return type specified.', 'line' => 1, 'ignorable' => true, 'identifier' => 'missingType.return'],
            ]]],
            'errors' => [],
        ];

        $previousDirectory = getcwd();
        chdir($root);
        try {
            $reports = [];
            foreach (['toon', 'markdown', 'compact', 'json'] as $mode) {
                $reports[$mode] = (new AgentErrorFormatter(['agentFormat' => ['outputMode' => $mode]]))->formatPhpstanJsonExport($payload);
            }
        } finally {
            if ($previousDirectory !== false) {
                chdir($previousDirectory);
            }
        }

        foreach (['toon', 'markdown', 'compact'] as $mode) {
            $report = $reports[$mode];
            foreach (['tests/Fixture/UndefinedMethods.php:11', 'Foo::first()', 'Foo::second()', 'method.notFound', '/elsewhere/Missing.php:1', 'Check the member name and the receiver type.'] as $needed) {
                TestCase::assertTrue(str_contains($report, $needed), $mode . ' should contain: ' . $needed);
            }

            TestCase::assertTrue(!str_contains($report, $root), $mode . ' should use paths relative to the working directory.');
            TestCase::assertSame(1, substr_count($report, 'Check the member name and the receiver type.'), $mode . ' should print a repair hint once per kind.');
            TestCase::assertTrue(!str_contains($report, 'treatPhpDocTypesAsCertain'), $mode . ' should not suggest to switch the check off.');
            TestCase::assertTrue(!str_contains($report, 'null'), $mode . ' should not print empty fields.');
            TestCase::assertTrue(strlen($report) * 2 < strlen($reports['json']), $mode . ' should be much smaller than the full JSON contract.');
        }

        TestCase::assertTrue(str_contains($reports['json'], $fixture . ':11'), 'JSON should keep absolute paths for programs.');
        TestCase::assertTrue(is_array(Toon::decode($reports['toon'])), 'TOON should stay decodable.');
        TestCase::assertTrue(str_contains($reports['markdown'], '```php'), 'Markdown should contain the affected code.');
    }
}
