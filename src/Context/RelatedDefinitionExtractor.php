<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Context;

use RuntimeException;
use Voku\PhpstanAgentFormat\Dto\RelatedDefinition;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;

final readonly class RelatedDefinitionExtractor
{
    public function __construct(
        private PhpSymbolScanner $symbolScanner,
        private Redactor $redactor,
    ) {
    }

    public function extract(string $file, int $line, SymbolContext $symbolContext): ?RelatedDefinition
    {
        if (!is_file($file)) {
            return null;
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            throw new RuntimeException(sprintf('Could not read file for related definition extraction: %s', $file));
        }

        try {
            $declaration = $this->symbolScanner->findRelatedDeclaration($file, $line, $symbolContext);
        } catch (RuntimeException) {
            return null;
        }

        if ($declaration === null || $declaration['line'] < 1) {
            return null;
        }

        return new RelatedDefinition(
            file: $declaration['file'] !== '' ? $declaration['file'] : $file,
            line: $declaration['line'],
            endLine: $declaration['endLine'],
            symbol: $this->redactor->redact($declaration['symbol']),
            kind: $declaration['kind'],
            snippet: [$this->compactDeclaration($lines, $declaration['line'])],
            attributes: $this->redactAttributes($declaration['attributes']),
        );
    }


    /**
     * @param list<string> $attributes
     * @return list<string>
     */
    private function redactAttributes(array $attributes): array
    {
        $redacted = [];
        foreach ($attributes as $attribute) {
            $redacted[] = $this->redactor->redact($attribute);
        }

        return $redacted;
    }

    /**
     * Redacts before cutting, because a pattern may not match the first half of a secret such as 'key=ab;cd', and
     * again after it, because a pattern may need the end of the declaration.
     *
     * @param list<string> $lines
     */
    private function compactDeclaration(array $lines, int $line): string
    {
        $parts = [];
        for ($i = $line, $count = count($lines); $i <= $count && count($parts) < 6; $i++) {
            $parts[] = trim($lines[$i - 1]);
            $joined = trim(implode(' ', $parts));
            foreach (['{', ';'] as $end) {
                if (str_contains($joined, $end)) {
                    $redacted = $this->redactor->redact($joined);
                    // The end that was found can be a part of the secret. If no other one is left, the first { or ; after it counts.
                    [$ends, $from] = str_contains($redacted, $end) ? [$end, 0] : ['{;', (int) strpos($redacted, '[REDACTED')];

                    return $this->redactor->redact(trim(substr($redacted, 0, $from + strcspn($redacted, $ends, $from) + 1)));
                }
            }
        }

        return $this->redactor->redact(trim(implode(' ', $parts)));
    }
}