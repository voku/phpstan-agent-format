<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

/**
 * Analysed source can use any encoding, but a report must be valid UTF-8. Works without ext-mbstring.
 */
final class Utf8
{
    /**
     * Replaces bytes that are not UTF-8 with U+FFFD.
     */
    public static function scrub(string $text): string
    {
        if (preg_match('//u', $text) === 1) {
            return $text;
        }

        $scrubbed = json_decode(json_encode($text, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), false, 512, JSON_THROW_ON_ERROR);

        return is_string($scrubbed) ? $scrubbed : $text;
    }

    /**
     * Cuts long text between two characters.
     */
    public static function truncate(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        while ($maxBytes > 0 && (ord($text[$maxBytes]) & 0xC0) === 0x80) {
            --$maxBytes;
        }

        return substr($text, 0, $maxBytes) . ' …';
    }
}
