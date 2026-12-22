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
     * The actionable part of a tip in one line, without console markup, bullets and links.
     */
    public static function plainText(string $tip): ?string
    {
        $parts = [];
        $lines = preg_split('/\R+/', self::stripFormatting($tip));
        foreach ($lines !== false ? $lines : [] as $line) {
            $line = trim(ltrim($line, "• \t-"));
            if ($line === '' || str_starts_with($line, 'Learn more')) {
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
