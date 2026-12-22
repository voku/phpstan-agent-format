<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

/**
 * Keeps text from outside (messages, rule identifiers, file names, notices) inside its one line of a text report.
 */
final class SingleLine
{
    /**
     * Control characters and every line break, also U+0085, U+2028 and U+2029. Matched as bytes, so invalid UTF-8 does no harm.
     */
    private const BREAKS = '[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9]';

    /**
     * Each run of control characters and line breaks becomes one space.
     */
    public static function flatten(string $text): string
    {
        return (string) preg_replace('/(?:' . self::BREAKS . ')++/', ' ', $text);
    }

    /**
     * Like flatten(), but keeps tabs: they are the indentation of source code.
     */
    public static function flattenCode(string $line): string
    {
        return implode("\t", array_map(self::flatten(...), explode("\t", $line)));
    }

    /**
     * Double-quoted, with the escapes of a JSON string.
     */
    public static function quote(string $text): string
    {
        return '"' . preg_replace_callback(
            '/["\\\\]|' . self::BREAKS . '/',
            static fn (array $match): string => $match[0] === "\x7F" ? '\u007f' : substr((string) json_encode($match[0]), 1, -1),
            $text,
        ) . '"';
    }
}
