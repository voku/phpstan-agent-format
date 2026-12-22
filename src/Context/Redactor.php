<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Context;

use InvalidArgumentException;

final class Redactor
{
    private const MARKER = '[REDACTED]';

    private const FAILURE_MARKER = '[REDACTED: redactPatterns failed on this text]';

    /**
     * Needs no escaping inside a pattern, so `path/key`, `path\/key` and `\Qpath/key\E` all keep their meaning.
     */
    private const DELIMITER = "\x01";

    /**
     * @var list<list<string>> the readings of each pattern
     */
    private readonly array $patterns;

    /**
     * @param list<string> $patterns
     *
     * @throws InvalidArgumentException if a pattern is not a valid regex: skipping it would print what it should hide
     */
    public function __construct(array $patterns)
    {
        $this->patterns = array_map($this->readings(...), $patterns);
    }

    public function redact(string $value): string
    {
        $isUtf8 = self::isUtf8($value);
        foreach ($this->patterns as $readings) {
            $value = count($readings) === 1
                ? preg_replace($readings[0], self::MARKER, $value)
                : $this->redactInEveryReading($readings, $value);
            if ($value === null) {
                // For example the backtrack limit, or invalid UTF-8 with the u flag. Nobody knows what the text contains.
                return self::FAILURE_MARKER;
            }
        }

        // Without the u flag, `key=.{3}` can end inside of a character. No output format could print the rest of it.
        return $isUtf8 && !self::isUtf8($value) ? self::FAILURE_MARKER : $value;
    }

    private static function isUtf8(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }

    /**
     * All readings search the same text. One after the other, the marker of the first could split a match of the
     * second, and the end of a secret such as `/api_key=ab/cd` would stay visible.
     *
     * @param list<string> $readings
     */
    private function redactInEveryReading(array $readings, string $value): ?string
    {
        $matched = [];
        foreach ($readings as $regex) {
            if (preg_match_all($regex, $value, $matches, PREG_OFFSET_CAPTURE) === false) {
                return null;
            }
            foreach ($matches[0] as [$text, $start]) {
                $matched[] = [$start, $start + strlen($text)];
            }
        }
        sort($matched);

        $redacted = '';
        $position = 0;
        $end = -1;
        foreach ($matched as [$matchStart, $matchEnd]) {
            if ($matchStart > $end) {
                $redacted .= substr($value, $position, $matchStart - $position) . self::MARKER;
            }
            $end = max($end, $matchEnd);
            $position = $end;
        }

        return $redacted . substr($value, $position);
    }

    /**
     * The documented form has no delimiters. A pattern that is also a complete PHP regex, such as `/key=\S+/i` or
     * `#key=\S+#`, is applied in both readings: redacting too much is visible, redacting too little is a silent leak.
     *
     * @return list<string>
     */
    private function readings(string $pattern): array
    {
        $documented = self::DELIMITER . $pattern . self::DELIMITER;
        $error = $this->compileError($documented);
        $delimited = $this->delimitedReading($pattern);

        if ($delimited === null) {
            if ($error !== null) {
                throw new InvalidArgumentException(sprintf(
                    'agentFormat.redactPatterns contains an invalid regex: %s (%s).',
                    $pattern,
                    str_ends_with($pattern, '\\') ? 'backslash at the end' : $error,
                ));
            }

            return [$documented];
        }

        // `|key=\S+|` starts with an empty alternative: without delimiters it matches everywhere and redacts nothing.
        if ($error !== null || preg_match($documented, '') === 1) {
            return [$delimited];
        }

        return [$documented, $delimited];
    }

    private function delimitedReading(string $pattern): ?string
    {
        $regex = trim($pattern);
        $start = substr($regex, 0, 1);
        $end = strtr($start, '([{<', ')]}>');
        if (substr($regex, 1, 1) === $end) {
            return null; // an empty regex, for example `//`
        }

        // Without flags these are normal at both ends of the documented form, for example `(secret|token)` or `'.+'`.
        if (str_ends_with($regex, $end) && str_contains('([<"\'.', $start)) {
            return null;
        }

        return $this->compileError($regex) === null ? $regex : null;
    }

    private function compileError(string $regex): ?string
    {
        $error = 'unknown error';
        set_error_handler(static function (int $type, string $message) use (&$error): bool {
            $error = str_replace('preg_match(): ', '', $message);

            return true;
        });

        try {
            return preg_match($regex, '') === false ? $error : null;
        } finally {
            restore_error_handler();
        }
    }
}
