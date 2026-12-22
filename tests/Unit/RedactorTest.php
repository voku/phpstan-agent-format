<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use InvalidArgumentException;
use Voku\PhpstanAgentFormat\Context\PhpSymbolScanner;
use Voku\PhpstanAgentFormat\Context\Redactor;
use Voku\PhpstanAgentFormat\Context\RelatedDefinitionExtractor;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\CodeSnippet;
use Voku\PhpstanAgentFormat\Dto\ContextTrace;
use Voku\PhpstanAgentFormat\Dto\FileLocation;
use Voku\PhpstanAgentFormat\Dto\FixHint;
use Voku\PhpstanAgentFormat\Dto\RelatedDefinition;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;
use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class RedactorTest
{
    private const FAILED = '[REDACTED: redactPatterns failed on this text]';

    public static function run(): void
    {
        self::assertDocumentedFormKeepsItsMeaning();
        self::assertPatternsWithDelimitersRedact();
        self::assertInvalidPatternsAreConfigurationErrors();
        self::assertRuntimeFailuresHideTheText();
        self::assertDeclarationsAreRedactedBeforeTheyAreCut();
    }

    private static function assertDocumentedFormKeepsItsMeaning(): void
    {
        foreach ([
            ['(?i)password\s*=\s*.+', 'x PASSWORD = abc', 'x [REDACTED]'],
            ['(secret|token)', 'a secret token (secret)', 'a [REDACTED] [REDACTED] ([REDACTED])'],
            ['(\w+)', 'a b', '[REDACTED] [REDACTED]'],
            ['#[0-9]+#', 'id #123# end', 'id [REDACTED] end'],
            ['\#[0-9]+#', 'id #123# or 123', 'id [REDACTED] or 123'],
            ["'.+?'", "login('abc') from \$user", 'login([REDACTED]) from $user'],
            ['".+?"', 'login("abc") from $user', 'login([REDACTED]) from $user'],
            ['<\w+>', 'mail <root> of root', 'mail [REDACTED] of root'],
            ['[x-z]', 'a x-z', 'a [REDACTED]-[REDACTED]'],
            ['/etc/passwd', 'cat /etc/passwd etc', 'cat [REDACTED] etc'],
            ['//', 'a // b', 'a [REDACTED] b'],
            ['path/key=\S+', 'path/key=abc', '[REDACTED]'],
            ['path\/key=\S+', 'path/key=abc', '[REDACTED]'],
            ['\Qpath/key=\E\S+', 'path/key=abc', '[REDACTED]'],
        ] as [$pattern, $text, $expected]) {
            TestCase::assertSame($expected, (new Redactor([$pattern]))->redact($text), sprintf('Documented form without delimiters: %s', $pattern));
        }
    }

    private static function assertPatternsWithDelimitersRedact(): void
    {
        foreach ([
            '/api_key=\S+/i',
            '~api_key=\S+~i',
            '#api_key=\S+#i',
            '{api_key=\S+}i',
            '(api_key=\S+)i',
            '|api_key=\S+|i',
            '/API_KEY=\S+/',
            '#API_KEY=\S+#',
            '%API_KEY=\S+%',
        ] as $pattern) {
            TestCase::assertSame('x [REDACTED] y', (new Redactor([$pattern]))->redact('x API_KEY=abc y'), sprintf('Pattern with delimiters: %s', $pattern));
        }

        // Both readings are possible here, so the text is redacted in both.
        TestCase::assertSame('[REDACTED] and [REDACTED]', (new Redactor(['#secret-\w+#']))->redact('#secret-a# and secret-b'), 'An ambiguous pattern is applied in both readings.');

        foreach ([
            ['/api_key=\S+/', 'GET https://host/api_key=ab/SECRET now', 'GET https://host[REDACTED] now'],
            ['#token=\S+#', 'x#token=abc#SECRET token=b', 'x[REDACTED] [REDACTED]'],
            ['#a.*?#', '#abc# abc#d', '[REDACTED] [REDACTED]bc#d'],
        ] as [$pattern, $text, $expected]) {
            TestCase::assertSame($expected, (new Redactor([$pattern]))->redact($text), sprintf('A match of one reading must not split a match of the other: %s', $pattern));
        }
    }

    private static function assertInvalidPatternsAreConfigurationErrors(): void
    {
        foreach (['(api_key', '/(api_key/i', 'api_key\\'] as $pattern) {
            $error = null;
            try {
                new AgentErrorFormatter(['agentFormat' => ['redactPatterns' => ['fine', $pattern]]]);
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            }

            TestCase::assertTrue(is_string($error) && str_contains($error, 'agentFormat.redactPatterns') && str_contains($error, $pattern), sprintf('An invalid pattern must fail before a report exists and be named in the error: %s', $pattern));
        }

        foreach (['api_key=\S+', [123]] as $patterns) {
            $failed = false;
            try {
                new AgentErrorFormatter(['agentFormat' => ['redactPatterns' => $patterns]]);
            } catch (InvalidArgumentException) {
                $failed = true;
            }

            TestCase::assertTrue($failed, 'redactPatterns that are not a list of strings must not be ignored.');
        }
    }

    private static function assertRuntimeFailuresHideTheText(): void
    {
        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            TestCase::assertSame(self::FAILED, (new Redactor(['(a+)+$', 'unrelated']))->redact(str_repeat('a', 60) . '! api_key=abc'), 'A text on which a pattern runs into a PCRE limit must not be printed.');
            TestCase::assertSame(self::FAILED, (new Redactor(['/api_key=\w+/u']))->redact("\xFF api_key=abc"), 'Invalid UTF-8 with the u flag must not be printed.');
            TestCase::assertSame(self::FAILED, (new Redactor(['key=.{3}']))->redact('key=xyäbc'), 'A pattern that cuts a character must not leave a text that JSON cannot hold.');
            TestCase::assertSame('[REDACTED]bc', (new Redactor(['key=(?:\w|ä){3}']))->redact('key=xyäbc'), 'A pattern that ends between two characters is no failure.');
            TestCase::assertSame("\xFF [REDACTED]", (new Redactor(['key=\w+']))->redact("\xFF key=abc"), 'A text that is not UTF-8 is redacted as usual.');
        } finally {
            restore_error_handler();
        }

        TestCase::assertSame([], $warnings, 'Redaction must not raise PHP warnings.');
    }

    private static function assertDeclarationsAreRedactedBeforeTheyAreCut(): void
    {
        $fixture = sys_get_temp_dir() . '/phpstan-agent-format-declaration-fixture-' . sha1((string) microtime(true)) . '.php';
        file_put_contents($fixture, <<<'PHP'
<?php

final class DeclarationFixture
{
    public string $dsn = 'key=ab;cd'; public string $token = 'hunter2'; // key=1
    public string $brace = 'key=ab{cd'; public string $other = 'visible';
    public function split(string $by = ';', string $key = 'key=1'): void {}
    public function join(string $by = ';', string $password = ''): void {}
    public string $long = 'LONGkey=abcdefghijklmnopqrstuvwxyz';
}
PHP);
        file_put_contents($fixture, str_replace('LONG', str_repeat('x', 360), (string) file_get_contents($fixture)));

        try {
            $context = new SymbolContext('DeclarationFixture', null, 'dsn', null, null, null, null, null);
            foreach ([
                // The semicolon inside of the secret is not the end of the declaration.
                [["'key=[^']+'"], 'public string $dsn = [REDACTED]'],
                // This pattern needs the end of the declaration, which is not printed.
                [['key=1', 'dsn = .+;$'], 'public string $[REDACTED]'],
            ] as [$patterns, $expected]) {
                $definition = self::definition($patterns, $fixture, 5, $context);
                TestCase::assertSame([$expected], $definition?->snippet, 'The declaration must be redacted before it is cut.');
            }

            $context = new SymbolContext('DeclarationFixture', null, 'brace', null, null, null, null, null);
            $definition = self::definition(["key=[^']+"], $fixture, 6, $context);
            TestCase::assertSame(["public string \$brace = '[REDACTED]'"], $definition?->snippet, 'A brace inside of the secret must not take the next declaration along.');

            $context = new SymbolContext('DeclarationFixture', 'split', null, null, null, null, null, null);
            $definition = self::definition(["key=[^']+"], $fixture, 7, $context);
            TestCase::assertSame(["public function split(string \$by = ';', string \$key = '[REDACTED]'): void"], $definition?->snippet, 'A semicolon before the brace is not the end of a method.');

            $context = new SymbolContext('DeclarationFixture', 'join', null, null, null, null, null, null);
            $definition = self::definition(['(?i)password\s*=\s*.+'], $fixture, 8, $context);
            TestCase::assertSame(["public function join(string \$by = ';', string \$[REDACTED]"], $definition?->snippet, 'A semicolon before a redacted brace is not the end of a method.');

            $context = new SymbolContext('DeclarationFixture', null, 'long', null, null, null, null, null);
            $definition = self::definition(["key=[^']+'"], $fixture, 9, $context);
            TestCase::assertSame(["public string \$long = '" . str_repeat('x', 360) . '[REDACTED]'], $definition?->snippet, 'The length limit must not leave the first part of a secret.');
        } finally {
            unlink($fixture);
        }
    }

    /**
     * @param list<string> $patterns
     */
    private static function definition(array $patterns, string $file, int $line, SymbolContext $context): ?RelatedDefinition
    {
        return (new RelatedDefinitionExtractor(new PhpSymbolScanner(), new Redactor($patterns)))->extract(new AgentIssue(
            id: 'i1',
            message: 'Broken.',
            ruleIdentifier: null,
            location: new FileLocation($file, $line),
            symbolContext: $context,
            snippet: new CodeSnippet($line, $line, []),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('root', 'repair'),
        ));
    }
}
