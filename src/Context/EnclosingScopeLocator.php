<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Context;

use PhpToken;
use Voku\PhpstanAgentFormat\Dto\EnclosingScope;

/**
 * Finds the function, method or class around a line.
 *
 * It runs for every file with issues, so it only tokenizes: that is much cheaper than building an AST and still works
 * for files that do not parse.
 */
final class EnclosingScopeLocator
{
    private const CLASS_LIKE = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    /** Text in strings and templates is skipped too: a brace in it is not a block. */
    private const IGNORED = [T_WHITESPACE, T_COMMENT, T_OPEN_TAG, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML];

    /**
     * Only the latest file is kept: issues arrive grouped by file.
     *
     * @var array{file:string,code:string|false,scopes:list<EnclosingScope>}|null
     */
    private ?array $latest = null;

    public function locate(string $file, int $line): ?EnclosingScope
    {
        $best = null;
        foreach ($this->scopes($file) as $scope) {
            if ($line < $scope->startLine || $line > $scope->endLine) {
                continue;
            }
            if ($best === null || $scope->startLine >= $best->startLine) {
                $best = $scope;
            }
        }

        return $best;
    }

    /**
     * @return list<EnclosingScope>
     */
    private function scopes(string $file): array
    {
        // A reused formatter must see edits, and file times are too coarse to detect them.
        $code = is_file($file) ? @file_get_contents($file) : false;
        if ($this->latest !== null && $this->latest['file'] === $file && $this->latest['code'] === $code) {
            return $this->latest['scopes'];
        }

        $scopes = is_string($code) ? $this->parse($code) : [];
        $this->latest = ['file' => $file, 'code' => $code, 'scopes' => $scopes];

        return $scopes;
    }

    /**
     * @return list<EnclosingScope>
     */
    private function parse(string $code): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn (PhpToken $token): bool => !$token->is(self::IGNORED),
        ));

        $scopes = [];
        /** @var list<array{symbol:string,startLine:int,class:bool,depth:int}> $open */
        $open = [];
        $pending = null;
        $namespace = '';
        $depth = 0;
        $parentheses = 0;
        $statementLine = 1;
        $atStatementStart = true;

        foreach ($tokens as $index => $token) {
            if ($atStatementStart) {
                $statementLine = $token->line;
                $atStatementStart = false;
            }

            if ($token->is(T_NAMESPACE)) {
                $name = $tokens[$index + 1] ?? null;
                $namespace = $name !== null && $name->is([T_STRING, T_NAME_QUALIFIED]) ? $name->text : '';
            }

            $declaration = $this->declaration($tokens, $index);
            if ($declaration !== null) {
                $class = $declaration['class'] ? null : $this->currentClass($open);
                $pending = [
                    'symbol' => $class !== null ? $class . '::' . $declaration['name'] : $declaration['name'],
                    'startLine' => $statementLine,
                    'class' => $declaration['class'],
                ];
            }

            if ($token->is(['(', '[', T_ATTRIBUTE])) {
                ++$parentheses;
            } elseif ($token->is([')', ']'])) {
                $parentheses = max(0, $parentheses - 1);
            } elseif ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
                if ($pending !== null && $parentheses === 0) {
                    $open[] = $pending + ['depth' => $depth];
                    $pending = null;
                }
                $atStatementStart = $parentheses === 0;
            } elseif ($token->is('}')) {
                $last = $open[array_key_last($open) ?? -1] ?? null;
                if ($last !== null && $last['depth'] === $depth) {
                    $scopes[] = new EnclosingScope($last['symbol'], $last['startLine'], $token->line, $namespace);
                    array_pop($open);
                }
                $depth = max(0, $depth - 1);
                $atStatementStart = $parentheses === 0;
            } elseif ($token->is(';')) {
                if ($pending !== null && $parentheses === 0) {
                    // Abstract or interface method without a body.
                    $scopes[] = new EnclosingScope($pending['symbol'], $pending['startLine'], $token->line, $namespace);
                    $pending = null;
                }
                $atStatementStart = $parentheses === 0;
            }
        }

        return $scopes;
    }

    /**
     * @param list<PhpToken> $tokens
     * @return array{name:string,class:bool}|null
     */
    private function declaration(array $tokens, int $index): ?array
    {
        $token = $tokens[$index];
        $previous = $tokens[$index - 1] ?? null;
        if ($previous !== null && $previous->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_CONST, T_USE])) {
            return null;
        }

        $next = $tokens[$index + 1] ?? null;
        if ($token->is(self::CLASS_LIKE)) {
            return $next !== null && $next->is(T_STRING) ? ['name' => $next->text, 'class' => true] : null;
        }

        if (!$token->is(T_FUNCTION)) {
            return null;
        }

        if ($next !== null && $next->text === '&') {
            $next = $tokens[$index + 2] ?? null;
        }

        // Method names may be reserved words, closures have no name at all.
        return $next !== null && preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/', $next->text) === 1
            ? ['name' => $next->text, 'class' => false]
            : null;
    }

    /**
     * @param list<array{symbol:string,startLine:int,class:bool,depth:int}> $open
     */
    private function currentClass(array $open): ?string
    {
        $last = $open[array_key_last($open) ?? -1] ?? null;

        return $last !== null && $last['class'] ? $last['symbol'] : null;
    }
}
