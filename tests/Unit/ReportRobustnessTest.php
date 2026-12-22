<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use Voku\PhpstanAgentFormat\Context\EnclosingScopeLocator;
use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

/**
 * Unusual but valid input must neither break the report nor lead an agent to the wrong place.
 *
 * @phpstan-type Message array{message: string, line: int, identifier: string, tip?: string}
 */
final class ReportRobustnessTest
{
    private const MODES = ['toon', 'json', 'ndjson', 'markdown', 'compact'];

    public static function run(): void
    {
        $directory = sys_get_temp_dir() . '/phpstan-agent-format-robustness-' . sha1((string) microtime(true));
        mkdir($directory);

        try {
            self::assertTipsKeepTheirCharacters();
            self::assertSourceInOtherEncodingsIsReported($directory);
            self::assertHugeBudgetKeepsEverything();
            self::assertFileNamedLikeThePlaceholderKeepsItsLocation();
            self::assertDefinitionsUseTheFullClassName($directory);
            self::assertDefinitionsKeepStringsAndHiddenParameters($directory);
            self::assertDefinitionsReplaceSignaturesCutInTheSnippet($directory);
            self::assertAttributesCannotStopTheReport($directory);
            self::assertNamespacesSeparateScopes($directory);
            self::assertScopesIgnoreBracesInStrings($directory);
            self::assertScopesFollowFileChanges($directory);
        } finally {
            $files = glob($directory . '/*.php');
            array_map(unlink(...), $files !== false ? $files : []);
            rmdir($directory);
        }
    }

    private static function assertTipsKeepTheirCharacters(): void
    {
        foreach (self::MODES as $mode) {
            $report = self::report($mode, ['/project/A.php' => [
                ['message' => 'First.', 'line' => 1, 'identifier' => 'a.first', 'tip' => '→ Use a guard'],
                ['message' => 'Second.', 'line' => 2, 'identifier' => 'a.second', 'tip' => "\n  • Use \u{0445}\r\n  - Use a type"],
            ]]);
            $report = str_replace(['\u2192', '\u0445'], ['→', "\u{0445}"], $report);

            TestCase::assertTrue(str_contains($report, '→ Use a guard'), $mode . ' should not cut characters that share bytes with a bullet.');
            TestCase::assertTrue(str_contains($report, "Use \u{0445} Use a type"), $mode . ' should join the lines of a tip.');
            TestCase::assertTrue(!str_contains($report, '•') && !str_contains($report, '\u2022'), $mode . ' should remove list bullets.');
        }
    }

    private static function assertSourceInOtherEncodingsIsReported(string $directory): void
    {
        file_put_contents($directory . '/Latin1.php', "<?php\n\$name = 'caf\xe9';\n" . '$long = \'' . str_repeat("\u{20ac}", 200) . "';\n");

        $files = [$directory . '/Latin1.php' => [['message' => 'In another encoding.', 'line' => 2, 'identifier' => 'a.first']]];
        foreach (self::MODES as $mode) {
            $report = self::report($mode, $files);

            TestCase::assertTrue(str_contains($report, 'In another encoding.'), $mode . ' should report issues in files that are not UTF-8.');
            TestCase::assertSame(1, preg_match('//u', $report), $mode . ' should always be valid UTF-8.');
        }

        $report = self::report('markdown', $files);
        TestCase::assertTrue(str_contains($report, "\u{20ac} …"), 'Long lines should be cut between characters.');
        TestCase::assertSame(1, substr_count($report, "\u{fffd}"), 'Only the byte that is not UTF-8 should be replaced.');
    }

    private static function assertHugeBudgetKeepsEverything(): void
    {
        $files = [];
        for ($i = 0; $i < 3; ++$i) {
            $files['/project/A' . $i . '.php'] = [['message' => sprintf('Call to an undefined method A%d::run().', $i), 'line' => 1, 'identifier' => 'method.notFound']];
        }

        foreach (self::MODES as $mode) {
            TestCase::assertTrue(!str_contains(self::report($mode, $files, ['tokenBudget' => PHP_INT_MAX]), 'Incomplete report'), $mode . ' should treat the largest budget as no limit.');
        }
    }

    private static function assertFileNamedLikeThePlaceholderKeepsItsLocation(): void
    {
        $report = self::report('compact', ['unknown.php' => [['message' => 'Something is wrong.', 'line' => 3, 'identifier' => 'a.first']]]);

        TestCase::assertTrue(str_contains($report, 'unknown.php:3'), 'A real file called unknown.php should keep its location.');
    }

    private static function assertDefinitionsUseTheFullClassName(string $directory): void
    {
        file_put_contents($directory . '/Mailers.php', <<<'PHP'
<?php
namespace First;
class Mailer {
    public function send(string $a): void {}
}
namespace Second;
class Mailer {
    public function send(int $b): void {}
}
namespace Third;
function run(\First\Mailer $mailer): void {
    $mailer->send(null);
}
PHP);

        $first = self::definition($directory . '/Mailers.php', 'Parameter #1 $a of method First\Mailer::send() expects string, null given.', 12);
        TestCase::assertSame('public function send(string $a): void', $first, 'The definition should belong to the class in the message, not to a neighbour with the same short name.');

        $unknown = self::definition($directory . '/Mailers.php', 'Parameter #1 $a of method Elsewhere\Mailer::send() expects string, null given.', 12);
        TestCase::assertSame('function run(\First\Mailer $mailer): void', $unknown, 'Without the real class, only the surrounding function is certain.');
    }

    private static function assertDefinitionsKeepStringsAndHiddenParameters(string $directory): void
    {
        file_put_contents($directory . '/Writer.php', <<<'PHP'
<?php
class Writer {
    public function run(): void
    {
        $this->write(1);
    }

    public function write(
        string $separator = 'a  b, ( c',
        int $count = 1,
    ): void {}
}
PHP);
        $message = 'Parameter #1 $separator of method Writer::write() expects string, int given.';
        $signature = "public function write(string \$separator = 'a  b, ( c', int \$count = 1): void";

        TestCase::assertSame($signature, self::definition($directory . '/Writer.php', $message, 5), 'Default values should be printed unchanged.');

        $files = [$directory . '/Writer.php' => [['message' => $message, 'line' => 5, 'identifier' => 'argument.type']]];
        TestCase::assertTrue(str_contains(self::report('compact', $files), $signature), 'A signature that starts in the snippet but continues below it should be shown.');
        TestCase::assertTrue(!str_contains(self::report('compact', $files, ['snippetLinesAfter' => 6]), 'def: '), 'A signature that the snippet shows completely should not be repeated.');
    }

    private static function assertDefinitionsReplaceSignaturesCutInTheSnippet(string $directory): void
    {
        $parameters = implode(', ', array_map(static fn (int $i): string => 'string $parameterNumber' . $i, range(1, 10)));
        file_put_contents($directory . '/Long.php', "<?php\nclass Long {\n    public function run(): void { \$this->send(1); }\n    public function send($parameters): void {}\n}\n");
        $files = [$directory . '/Long.php' => [[
            'message' => 'Parameter #1 $parameterNumber1 of method Long::send() expects string, int given.',
            'line' => 3,
            'identifier' => 'argument.type',
        ]]];

        foreach (['toon', 'markdown', 'compact'] as $mode) {
            TestCase::assertTrue(str_contains(self::report($mode, $files), "public function send($parameters): void"), $mode . ' should show a signature completely if the snippet cuts its line.');
        }
    }

    private static function assertAttributesCannotStopTheReport(string $directory): void
    {
        file_put_contents($directory . '/Attributes.php', "<?php\n#[Limit(INF, 'caf\xe9')]\nfunction limited(string \$text = 'a\nb'): void {\n}\n\n\n\n\nlimited(1);\n");

        TestCase::assertSame(
            "function limited(string \$text = 'a b'): void",
            self::definition($directory . '/Attributes.php', 'Parameter #1 $text of function limited expects string, int given.', 9),
            'Attribute values that JSON cannot express should not matter, and a signature is one line.',
        );
    }

    private static function assertNamespacesSeparateScopes(string $directory): void
    {
        file_put_contents($directory . '/Namespaces.php', <<<'PHP'
<?php
namespace First {
    class Service { function name(): string { return load(); } }
}
namespace Second {
    class Service { function name(): string { return load(); } }
}
PHP);

        /** @var array{clusters: list<mixed>} $report */
        $report = json_decode(self::report('json', [$directory . '/Namespaces.php' => [
            ['message' => 'Method First\Service::name() should return string but returns string|null.', 'line' => 3, 'identifier' => 'return.type'],
            ['message' => 'Method Second\Service::name() should return string but returns string|null.', 'line' => 6, 'identifier' => 'return.type'],
        ]]), true, 512, JSON_THROW_ON_ERROR);

        TestCase::assertSame(2, count($report['clusters']), 'Methods of different classes should not share a cluster because of equal short names.');
    }

    private static function assertScopesIgnoreBracesInStrings(string $directory): void
    {
        file_put_contents($directory . '/Braces.php', <<<'PHP'
<?php
function closing(string $x): int {
    echo "{$x}}";
    return 1;
}
function opening(string $x): int {
    echo "{$x}{";
    return 1;
}
function after(): int {
    return 1;
}
PHP);

        $locator = new EnclosingScopeLocator();
        $scopes = [];
        foreach ([4, 8, 11] as $line) {
            $scopes[] = $locator->locate($directory . '/Braces.php', $line)?->symbol;
        }

        TestCase::assertSame(['closing', 'opening', 'after'], $scopes, 'Braces in a string are text.');
    }

    private static function assertScopesFollowFileChanges(string $directory): void
    {
        $file = $directory . '/Changing.php';
        $locator = new EnclosingScopeLocator();

        file_put_contents($file, "<?php\nfunction one() {\n}\n");
        TestCase::assertSame('one', $locator->locate($file, 2)?->symbol, 'The scope should be found.');
        file_put_contents($file, "<?php\nfunction two() {\n}\n");
        TestCase::assertSame('two', $locator->locate($file, 2)?->symbol, 'A reused formatter should see edits.');
    }

    private static function definition(string $file, string $message, int $line): ?string
    {
        /** @var array{clusters: non-empty-list<array{representativeIssues: non-empty-list<array{relatedDefinition: array{snippet: list<string>}|null}>}>} $report */
        $report = json_decode(self::report('json', [$file => [['message' => $message, 'line' => $line, 'identifier' => 'argument.type']]]), true, 512, JSON_THROW_ON_ERROR);

        return $report['clusters'][0]['representativeIssues'][0]['relatedDefinition']['snippet'][0] ?? null;
    }

    /**
     * @param array<string, list<Message>> $files
     * @param array<string, mixed> $config
     */
    private static function report(string $mode, array $files, array $config = []): string
    {
        $export = ['totals' => ['errors' => 0, 'file_errors' => 0], 'files' => [], 'errors' => []];
        foreach ($files as $file => $messages) {
            $export['totals']['file_errors'] += count($messages);
            $export['files'][$file] = ['errors' => count($messages), 'messages' => $messages];
        }

        return (new AgentErrorFormatter(['agentFormat' => ['outputMode' => $mode] + $config]))->formatPhpstanJsonExport($export);
    }
}
