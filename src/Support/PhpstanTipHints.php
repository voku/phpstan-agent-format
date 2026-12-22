<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

final class PhpstanTipHints
{
    public const PHPDOC_TYPE_ORIGIN_FRAGMENT = 'because the type is coming from a phpdoc';

    public static function stripFormatting(string $value): string
    {
        $plain = preg_replace('/<[^>]+>/', '', $value);
        if (!is_string($plain)) {
            return $value;
        }

        return trim($plain);
    }

    /**
     * The lines with text, without console markup and bullets.
     *
     * @return list<string>
     */
    public static function lines(string $tip): array
    {
        // Neither \R nor a trim() list with a bullet: both work on bytes and would cut other UTF-8 characters.
        $lines = array_map(
            static fn (string $line): string => trim(preg_replace('/^(?:[\s-]|•)+/', '', $line) ?? $line),
            explode("\n", str_replace("\r", "\n", self::stripFormatting($tip))),
        );

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /**
     * The actionable part of a tip in one line, without console markup, bullets and links.
     */
    public static function plainText(string $tip): ?string
    {
        $parts = [];
        foreach (self::lines($tip) as $line) {
            if (str_starts_with($line, 'Learn more')) {
                continue;
            }

            // The original tip invites agents to switch the check off for the whole project.
            $parts[] = str_contains(strtolower($line), self::PHPDOC_TYPE_ORIGIN_FRAGMENT)
                ? 'The type comes from a PHPDoc, so it is only as reliable as that PHPDoc.'
                : str_replace('%configurationFile%', 'the PHPStan configuration', $line);
        }

        return $parts !== [] ? implode(' ', $parts) : null;
    }
}
