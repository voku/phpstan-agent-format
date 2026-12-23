<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

/**
 * Small helpers for PHPStan type descriptions such as `array<int, string>|null`.
 */
final class TypeStrings
{
    /**
     * A string literal such as 'HTTP 200 OK' or 'it\'s'. PHPStan prints the keys of a shape without escapes, so a key
     * such as 'App\' may end with a backslash.
     */
    private const LITERAL = '(?:(?<=[{ ])(?:\'[^\']*+\'|"[^"]*+")(?=\??: )|\'(?:[^\'\\\\]++|\\\\.)*+\'|"(?:[^"\\\\]++|\\\\.)*+")';

    /**
     * @return list<string>
     */
    public static function topLevelUnion(string $type): array
    {
        $structure = self::maskLiterals($type);
        $parts = [];
        $start = 0;
        $depth = 0;

        for ($i = 0, $length = strlen($type); $i < $length; ++$i) {
            $character = $structure[$i];

            if (str_contains('<{([', $character)) {
                ++$depth;
            } elseif (str_contains('>})]', $character)) {
                $depth = max(0, $depth - 1);
            } elseif ($character === '|' && $depth === 0) {
                $parts[] = trim(substr($type, $start, $i - $start));
                $start = $i + 1;
            }
        }

        $parts[] = trim(substr($type, $start));

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * Replaces the content of every string literal, so that only the structure of the type is left. Offsets stay the same.
     */
    public static function maskLiterals(string $type): string
    {
        return preg_replace_callback(
            '/' . self::LITERAL . '/s',
            static fn (array $match): string => "'" . str_repeat('_', strlen($match[0]) - 2) . "'",
            $type,
        ) ?? $type;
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
        return preg_match('/(?<![\\\\\w$-])mixed(?![\\\\\w-]|\??:)/i', self::maskLiterals($type)) === 1;
    }

    public static function isGeneric(string $type): bool
    {
        return preg_match('/[A-Za-z_\\\\][A-Za-z0-9_\\\\-]*\s*<.+>/', self::withoutRanges(self::maskLiterals($type))) === 1;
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
            ['/' . self::LITERAL . '(*SKIP)(*FAIL)|(?<![\w.$-])-?\d+\.\d+(?!\w)/', '/' . self::LITERAL . '(*SKIP)(*FAIL)|(?<![\w.$-])-?\d+(?![\w.]|\??:)/'],
            ['float', 'int'],
            self::withoutRanges($type),
        ) ?? $type);

        return array_diff($baseTypes($inferred), $baseTypes($expected)) === [];
    }

    private static function withoutRanges(string $type): string
    {
        return preg_replace('/' . self::LITERAL . '(*SKIP)(*FAIL)|\b(int|float)<[^<>]*>/', '$1', $type) ?? $type;
    }

    public static function hasShape(string $type): bool
    {
        // `array{}` is just PHPStan's name for an empty array.
        return preg_match('/\b(?:array|list|object)\{(?!\})/i', $type) === 1;
    }
}
