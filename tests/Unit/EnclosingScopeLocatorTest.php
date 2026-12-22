<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use Voku\PhpstanAgentFormat\Context\EnclosingScopeLocator;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class EnclosingScopeLocatorTest
{
    public static function run(): void
    {
        $file = sys_get_temp_dir() . '/phpstan-agent-format-scope-' . sha1((string) microtime(true)) . '.php';
        file_put_contents($file, <<<'PHP'
<?php
function helper(): string
{
    return "{$_SERVER['x']}";
}
final class Shop
{
    public const LIST = [
        'a' => 1,
    ];

    #[\Deprecated]
    public function list(
        int $limit,
    ): callable {
        return function () use ($limit): string {
            return self::class . $limit;
        };
    }

    public function anonymous(): object
    {
        return new class {
            public function inner(): int
            {
                return 1;
            }
        };
    }
}
echo helper();
PHP);

        try {
            $locator = new EnclosingScopeLocator();
            $symbolAt = static fn (int $line): ?string => $locator->locate($file, $line)?->symbol;

            TestCase::assertSame('helper', $symbolAt(4), 'Interpolation braces must not close the function.');
            TestCase::assertSame('Shop', $symbolAt(9), 'Class members outside of methods belong to the class.');
            TestCase::assertSame('Shop::list', $symbolAt(14), 'Parameters belong to their method, also with a reserved word as name.');
            TestCase::assertSame('Shop::list', $symbolAt(17), 'Closures belong to the surrounding method.');
            TestCase::assertSame('Shop::anonymous', $symbolAt(28), 'Code after an anonymous class still belongs to the method.');
            TestCase::assertSame(null, $symbolAt(31), 'File-level code has no scope.');

            $method = $locator->locate($file, 17);
            TestCase::assertSame([12, 19], [$method?->startLine, $method?->endLine], 'The scope should span attributes, signature and body.');

            TestCase::assertSame(null, $locator->locate($file . '.missing', 1), 'A missing file has no scope.');
            file_put_contents($file . '.broken', "<?php\nfunction broken() {\n  return ;;\n");
            TestCase::assertSame(null, $locator->locate($file . '.broken', 3), 'An unclosed function must not crash the report.');
        } finally {
            foreach ([$file, $file . '.broken'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
