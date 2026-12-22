<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Context;

use PhpToken;
use RuntimeException;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\RelatedDefinition;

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

        // Members are matched by short class name, so the reported file is only a fallback: it can contain a wrapper
        // that has the same class and method name as the target.
        return $this->definition(
            fn (): ?array => $this->symbolScanner->findSymbolDeclaration($targetFile ?? $file, $issue->location->line, $symbols),
            RelatedDefinition::RELATION_TARGET,
        );
    }

    /**
     * @param callable(): (array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}|null) $find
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
            symbol: $declaration['symbol'],
            kind: $declaration['kind'],
            snippet: [$this->redactor->redact($this->signature($lines, $declaration['line']))],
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
        $signature = '';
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
                break;
            }

            $depth += $token->is(['(', '[']) ? 1 : ($token->is([')', ']']) ? -1 : 0);
            $signature .= $token->is(T_WHITESPACE) ? ' ' : $token->text;
        }

        $signature = trim(preg_replace(['/\s+/', '/([(\[]) /', '/,? ([)\]])/'], [' ', '$1', '$1'], $signature) ?? $signature);

        return strlen($signature) > self::MAX_SIGNATURE_LENGTH
            ? mb_strcut($signature, 0, self::MAX_SIGNATURE_LENGTH, 'UTF-8') . ' …'
            : $signature;
    }
}
