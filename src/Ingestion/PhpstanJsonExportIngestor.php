<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Ingestion;

use InvalidArgumentException;
use JsonException;
use Voku\PhpstanAgentFormat\Support\MetadataNormalizer;

final class PhpstanJsonExportIngestor
{
    /**
     * Errors PHPStan reports for an exception. A result with one of them leaves out all other errors.
     */
    private const EXCEPTION_IDENTIFIERS = ['phpstan.parse', 'phpstan.internal', 'phpstan.reflection'];

    /**
     * @param array<string, mixed>|string $payload
     * @return array{fileSpecificErrors:list<ImportedPhpstanError>,notFileSpecificErrors:list<string>}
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

                // PHPStan exports errors in traits as "/path/T.php (in context of class Foo)".
                $traitFile = preg_match('/^(.+) \(in context of (.+)\)$/', $file, $match) === 1 ? $match[1] : null;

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
                    $ignorable = ($message['ignorable'] ?? null) !== false;
                    $traitFilePath = isset($message['traitFilePath']) && is_string($message['traitFilePath']) && $message['traitFilePath'] !== '' ? $message['traitFilePath'] : $traitFile;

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
                        nonIgnorableException: !$ignorable && in_array($identifier, self::EXCEPTION_IDENTIFIERS, true),
                        ignorable: $ignorable,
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

        return [
            'fileSpecificErrors' => $fileSpecificErrors,
            'notFileSpecificErrors' => $notFileSpecificErrors,
        ];
    }

    private function decode(string $payload): mixed
    {
        $json = $this->normalizeJsonPayload($payload);

        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // A capture with stderr can end with warnings or, with -v, "Elapsed time: ...".
            $decoded = json_decode(substr($json, 0, (int) strrpos($json, '}') + 1), true);

            return $decoded ?? throw $exception;
        }
    }

    private function normalizeJsonPayload(string $payload): string
    {
        $trimmed = ltrim($payload);
        if (str_starts_with($trimmed, '{')) {
            return $trimmed;
        }

        $offset = 0;
        $lines = preg_split('/\R/', $trimmed);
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
