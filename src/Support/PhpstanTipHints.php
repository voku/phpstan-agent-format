<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

final class PhpstanTipHints
{
    public const PHPDOC_TYPE_ORIGIN_FRAGMENT = 'because the type is coming from a phpdoc';

    /**
     * From "If foo() is impure, add @phpstan-impure PHPDoc tag above its declaration."; core rules of PHPStan 2.1 give this tip.
     */
    public const RETURNED_VALUE_ORIGIN_FRAGMENT = '@phpstan-impure';

    public const DEFAULT_CONFIG_FILE = 'phpstan.neon';

    /**
     * Console style tags such as <fg=cyan>...</> or <info>...</info>, but not types such as array<int, string> or list<Error>.
     */
    private const CONSOLE_TAGS = '~</?(?:fg|bg|options|href)=[^<>]+>|</(?:info|comment|question|error)?>|(?<!\w)<(?:info|comment|question|error)>~i';

    public static function withConfigFile(string $tip, string $configFile): string
    {
        return str_replace('%configurationFile%', $configFile, $tip);
    }

    public static function stripFormatting(string $value): string
    {
        $plain = preg_replace(self::CONSOLE_TAGS, '', $value);
        if (!is_string($plain)) {
            return $value;
        }

        return trim($plain);
    }
}
