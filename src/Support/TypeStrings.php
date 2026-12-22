<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

/**
 * Small helpers for PHPStan type descriptions such as `array<int, string>|null`.
 */
final class TypeStrings
{
    /**
     * @return list<string>
     */
    public static function topLevelUnion(string $type): array
    {
        $type = trim($type);
        $parts = [];
        $current = '';
        $depth = 0;
        $quote = null;

        for ($i = 0, $length = strlen($type); $i < $length; ++$i) {
            $character = $type[$i];

            if ($quote !== null) {
                $quote = $character === $quote ? null : $quote;
            } elseif ($character === "'" || $character === '"') {
                $quote = $character;
            } elseif (str_contains('<{([', $character)) {
                ++$depth;
            } elseif (str_contains('>})]', $character)) {
                $depth = max(0, $depth - 1);
            } elseif ($character === '|' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }

            $current .= $character;
        }

        $parts[] = trim($current);

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * True when null is an explicit member of the type; `mixed` is deliberately not treated as nullable.
     */
    public static function hasNull(string $type): bool
    {
        return str_starts_with(trim($type), '?') || in_array('null', array_map(strtolower(...), self::topLevelUnion($type)), true);
    }

    public static function acceptsNull(string $type): bool
    {
        return self::hasNull($type) || self::isMixed($type);
    }

    public static function isMixed(string $type): bool
    {
        return in_array('mixed', array_map(strtolower(...), self::topLevelUnion($type)), true);
    }

    /**
     * True for `mixed` at any depth, but not for an array key with that name (`array{mixed: int}`).
     */
    public static function mentionsMixed(string $type): bool
    {
        $withoutLiterals = preg_replace('/\'[^\']*\'|"[^"]*"/', '', $type) ?? $type;

        return preg_match('/(?<![\\\\\w$-])mixed(?![\\\\\w-]|\??:)/i', $withoutLiterals) === 1;
    }

    public static function isGeneric(string $type): bool
    {
        return preg_match('/[A-Za-z_\\\\][A-Za-z0-9_\\\\-]*\s*<.+>/', self::withoutRanges($type)) === 1;
    }

    /**
     * True when only ranges such as `int<0, max>` and `float<0.0, 1.5>` or number literals keep the types from matching.
     */
    public static function differOnlyInRange(string $expected, string $inferred): bool
    {
        if (self::withoutRanges($expected . ' ' . $inferred) === $expected . ' ' . $inferred) {
            return false;
        }

        $baseTypes = static fn (string $type): array => self::topLevelUnion(preg_replace(
            ['/(?<![\w.\'"$-])-?\d+\.\d+(?![\w\'"])/', '/(?<![\w.\'"$-])-?\d+(?![\w.\'"]|\??:)/'],
            ['float', 'int'],
            self::withoutRanges($type),
        ) ?? $type);

        return array_diff($baseTypes($inferred), $baseTypes($expected)) === [];
    }

    private static function withoutRanges(string $type): string
    {
        return preg_replace('/\b(int|float)<[^<>]*>/', '$1', $type) ?? $type;
    }

    public static function hasShape(string $type): bool
    {
        // `array{}` is just PHPStan's name for an empty array.
        return preg_match('/\b(?:array|list|object)\{(?!\})/i', $type) === 1;
    }
}
