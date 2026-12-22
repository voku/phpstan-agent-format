<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Context;

use PhpToken;
use RuntimeException;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\RelatedDefinition;
use Voku\PhpstanAgentFormat\Support\Utf8;

/**
 * @phpstan-import-type Declaration from PhpSymbolScanner
 */
final readonly class RelatedDefinitionExtractor
{
    private const MAX_SIGNATURE_LINES = 30;
    private const MAX_SIGNATURE_LENGTH = 400;

    public function __construct(
        private PhpSymbolScanner $symbolScanner,
        private Redactor $redactor,
        private SymbolFileLocator $fileLocator = new SymbolFileLocator(),
    ) {
    }

    public function extract(AgentIssue $issue): ?RelatedDefinition
    {
        $file = $issue->location->file;
        if (!is_file($file)) {
            return null;
        }

        return $this->targetDefinition($issue, $file)
            ?? $this->definition(fn (): ?array => $this->symbolScanner->findNearestDeclaration($file, $issue->location->line), RelatedDefinition::RELATION_ENCLOSING);
    }

    /**
     * The declaration of the called or accessed symbol: this is what an agent would otherwise have to search for.
     */
    private function targetDefinition(AgentIssue $issue, string $file): ?RelatedDefinition
    {
        $symbols = $issue->symbolContext;
        $targetFile = match (true) {
            $symbols->className !== null => $this->fileLocator->classFile($symbols->className),
            $symbols->functionName !== null => $this->fileLocator->functionFile($symbols->functionName),
            default => null,
        };

        return $this->definition(
            fn (): ?array => $this->symbolScanner->findSymbolDeclaration($targetFile ?? $file, $symbols),
            RelatedDefinition::RELATION_TARGET,
        );
    }

    /**
     * @param callable(): (Declaration|null) $find
     */
    private function definition(callable $find, string $relation): ?RelatedDefinition
    {
        try {
            $declaration = $find();
        } catch (RuntimeException) {
            return null;
        }

        $lines = $declaration !== null ? @file($declaration['file'], FILE_IGNORE_NEW_LINES) : false;
        if ($declaration === null || $lines === false) {
            return null;
        }

        return new RelatedDefinition(
            file: $declaration['file'],
            line: $declaration['line'],
            endLine: $declaration['endLine'],
            symbol: $this->redactor->redact($declaration['symbol']),
            kind: $declaration['kind'],
            snippet: [$this->signature($lines, $declaration['line'])],
            attributes: array_map($this->redactor->redact(...), $declaration['attributes']),
            relation: $relation,
        );
    }

    /**
     * The declaration up to its body, without attributes (they are reported separately) and comments.
     *
     * @param list<string> $lines
     */
    private function signature(array $lines, int $line): string
    {
        $code = implode("\n", array_slice($lines, $line - 1, self::MAX_SIGNATURE_LINES));
        $parts = [];
        $depth = 0;
        $attributeDepth = 0;

        foreach (PhpToken::tokenize('<?php ' . $code) as $token) {
            if ($token->is([T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            if ($attributeDepth > 0 || $token->is(T_ATTRIBUTE)) {
                $attributeDepth += $token->is(['[', T_ATTRIBUTE]) ? 1 : ($token->is(']') ? -1 : 0);
                continue;
            }

            if ($depth === 0 && ($token->is('{') || $token->is(';'))) {
                $parts[] = $token->text;
                break;
            }

            // Only the layout between the tokens changes; string literals keep everything but line breaks.
            if ($token->is(T_WHITESPACE)) {
                if (!in_array(end($parts), ['(', '[', ' '], true)) {
                    $parts[] = ' ';
                }
                continue;
            }

            if ($token->is(['(', '['])) {
                ++$depth;
            } elseif ($token->is([')', ']'])) {
                --$depth;
                while (in_array(end($parts), [' ', ','], true)) {
                    array_pop($parts);
                }
            }
            $parts[] = str_replace(["\r\n", "\n"], ' ', $token->text);
        }

        // Redacted together with its end, because a pattern may need it, and before cutting, because a pattern may not match half a secret.
        $signature = rtrim($this->redactor->redact(trim(implode('', $parts))), ' ;{');

        return Utf8::truncate($signature, self::MAX_SIGNATURE_LENGTH);
    }
}
