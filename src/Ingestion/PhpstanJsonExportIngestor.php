<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Ingestion;

use InvalidArgumentException;
use JsonException;
use Voku\PhpstanAgentFormat\Support\MetadataNormalizer;

final class PhpstanJsonExportIngestor
{
    /**
     * @param array<string, mixed>|string $payload
     * @return array{fileSpecificErrors:list<ImportedPhpstanError>,notFileSpecificErrors:list<string>}
     * @throws InvalidArgumentException if it has no errors, but is not the export of a clean run either
     * @throws JsonException
     */
    public function ingest(array|string $payload): array
    {
        $decoded = is_string($payload) ? $this->decode($payload) : $payload;

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('PHPStan JSON export must decode to an object-like array.');
        }

        /** @var array<string, mixed> $decoded */
        $fileSpecificErrors = [];
        $files = $decoded['files'] ?? [];
        if (is_array($files)) {
            foreach ($files as $file => $entry) {
                if (!is_string($file) || !is_array($entry)) {
                    continue;
                }

                // PHPStan labels errors inside traits "Trait.php (in context of class Foo)"; the line belongs to the trait.
                $file = preg_replace('/ \(in context of [^()]+\)$/', '', $file) ?? $file;

                $messages = $entry['messages'] ?? [];
                if (!is_array($messages)) {
                    continue;
                }

                foreach ($messages as $message) {
                    if (!is_array($message) || !isset($message['message']) || !is_string($message['message']) || $message['message'] === '') {
                        continue;
                    }

                    $line = isset($message['line']) && is_int($message['line']) ? $message['line'] : 1;
                    $identifier = isset($message['identifier']) && is_string($message['identifier']) && $message['identifier'] !== '' ? $message['identifier'] : null;
                    $tip = isset($message['tip']) && is_string($message['tip']) && $message['tip'] !== '' ? $message['tip'] : null;
                    $metadata = isset($message['metadata']) && is_array($message['metadata']) ? MetadataNormalizer::normalize($message['metadata']) : [];
                    $nodeLine = isset($message['nodeLine']) && is_int($message['nodeLine']) ? $message['nodeLine'] : null;
                    $nodeType = isset($message['nodeType']) && is_string($message['nodeType']) && $message['nodeType'] !== '' ? $message['nodeType'] : null;
                    $traitFilePath = isset($message['traitFilePath']) && is_string($message['traitFilePath']) && $message['traitFilePath'] !== '' ? $message['traitFilePath'] : null;

                    $fileSpecificErrors[] = new ImportedPhpstanError(
                        message: $message['message'],
                        file: $file,
                        line: max(1, $line),
                        identifier: $identifier,
                        tip: $tip,
                        metadata: $metadata,
                        nodeLine: $nodeLine,
                        nodeType: $nodeType,
                        traitFilePath: $traitFilePath,
                        fixable: ($message['fixable'] ?? null) === true,
                        ignorable: ($message['ignorable'] ?? null) !== false,
                    );
                }
            }
        }

        $notFileSpecificErrors = [];
        $errors = $decoded['errors'] ?? [];
        if (is_array($errors)) {
            foreach ($errors as $error) {
                if (is_string($error) && $error !== '') {
                    $notFileSpecificErrors[] = $error;
                }
            }
        }

        if ($fileSpecificErrors === [] && $notFileSpecificErrors === [] && !$this->isCleanRun($decoded)) {
            throw new InvalidArgumentException('This is not the PHPStan JSON export of a clean run, but no errors could be read from it.');
        }

        return [
            'fileSpecificErrors' => $fileSpecificErrors,
            'notFileSpecificErrors' => $notFileSpecificErrors,
        ];
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function isCleanRun(array $decoded): bool
    {
        $totals = $decoded['totals'] ?? [];

        return ($decoded['files'] ?? null) === []
            && ($decoded['errors'] ?? null) === []
            && is_array($totals)
            && ($totals['errors'] ?? 0) === 0
            && ($totals['file_errors'] ?? 0) === 0;
    }

    private function decode(string $payload): mixed
    {
        try {
            return json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // The errors of a second export must not get lost.
            if (preg_match_all('/"totals"\s*:/', $payload) > 1) {
                throw $exception;
            }

            // A capture with stderr can start with notes and end with warnings or, with -v, "Elapsed time: ...".
            $json = $this->normalizeJsonPayload($payload);

            return json_decode($json, true) ?? json_decode($this->firstJsonObject($json), true) ?? throw $exception;
        }
    }

    /**
     * Everything up to the brace that closes the first one, or an empty string.
     */
    private function firstJsonObject(string $text): string
    {
        $depth = 0;
        $inString = false;
        $length = strlen($text);
        for ($i = strcspn($text, '{}"'); $i < $length; $i += 1 + strcspn($text, $inString ? '"\\' : '{}"', $i + 1)) {
            if ($text[$i] === '\\') {
                // the next character is escaped
                ++$i;
            } elseif ($text[$i] === '"') {
                $inString = !$inString;
            } else {
                $depth += $text[$i] === '{' ? 1 : -1;
                if ($depth === 0) {
                    return substr($text, 0, $i + 1);
                }
            }
        }

        return '';
    }

    private function normalizeJsonPayload(string $payload): string
    {
        $trimmed = ltrim($payload);
        if (str_starts_with($trimmed, '{')) {
            return $trimmed;
        }

        $offset = 0;
        $lines = preg_split('/\r\n?|\n/', $trimmed);
        if ($lines === false) {
            return $trimmed;
        }

        foreach ($lines as $line) {
            if (str_starts_with(ltrim($line), '{')) {
                return substr($trimmed, $offset + strspn($line, " \t"));
            }

            $offset += strlen($line) + 1;
        }

        return $trimmed;
    }
}
