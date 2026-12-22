<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

use Voku\PhpstanAgentFormat\Dto\FixHint;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;

/**
 * Decides the cluster kind and the fix hint of an issue, so that both always describe the same problem.
 */
final class IssueClassifier
{
    public const NULLABLE_PROPAGATION = 'nullable-propagation';

    private const FALLBACK_KIND = 'same-rule-same-symbol';

    /**
     * @var array<string, array{0: string, 1: string}> kind => [root cause, repair strategy]
     */
    private const KIND_HINTS = [
        'syntax-error' => [
            'PHP cannot parse this file; PHPStan hides all other errors until it can.',
            'Fix the PHP syntax first, then re-run PHPStan to get the hidden errors.',
        ],
        'phpstan-internal-error' => [
            'PHPStan or one of its extensions crashed; the result is incomplete.',
            'Do not change application code for this. Re-run with -v to get the stack trace, then fix or report the crash; raise --memory-limit if the message mentions the memory limit.',
        ],
        'unresolvable-symbol' => [
            'PHPStan cannot find a symbol the code refers to.',
            'Check the spelling, the imports and autoloading, or make the symbol discoverable (scanFiles, scanDirectories or a stub file).',
        ],
        'debug-output' => [
            'A PHPStan debug call prints a type or the scope; this is not a defect of the code.',
            'Read the output in the message, then remove the call.',
        ],
        'stale-ignore-noise' => [
            'An ignoreErrors entry no longer matches any reported error.',
            'Remove the entry from the PHPStan config or baseline, even if the reported location is a PHP file; do not change types. If the issue has fixable: true, `phpstan analyse --fix` removes it.',
        ],
        'invalid-ignore-comment' => [
            'PHPStan cannot parse a @phpstan-ignore comment.',
            'Fix the comment syntax: error identifiers separated by commas, each with an optional reason in parentheses.',
        ],
        'redundant-null-handling' => [
            'The outcome of ??, isset(), empty() or ?-> is already known.',
            'If the operand always exists, remove the redundant operator, or correct the declared type if null is really possible; if it never exists, fix the variable or offset name or the declared shape.',
        ],
        'known-condition' => [
            'The outcome of this condition is already known from the types.',
            'Remove the redundant check, or fix the comparison or the declared type if the check is meant to matter.',
        ],
        'too-wide-type' => [
            'The declared type contains a part that is never used.',
            'Narrow the declared type by removing the unused part; check overriding methods first if there are any.',
        ],
        'dead-code' => [
            'The reported code has no effect, or its value is never used.',
            'Use the value if it was meant to matter, otherwise remove the code; an underscore prefix marks an intentionally unused variable or parameter.',
        ],
        'discarded-result' => [
            'The return value of a #[NoDiscard] call is not used.',
            'Use the return value; cast the call to (void) only if the value is really not needed.',
        ],
        'missing-return' => [
            'Not every code path returns a value.',
            'Add the missing return or throw, or correct the return type if no value is meant to be returned.',
        ],
        'missing-override-attribute' => [
            'The declaration overrides a parent declaration without the #[\\Override] attribute.',
            'Add #[\\Override] to the declaration.',
        ],
        'purity-contract' => [
            'The code does not match its purity tag or the purity its parent declares.',
            'Remove the side effect if the code is meant to be pure, otherwise correct or remove the purity tag (@phpstan-pure, @phpstan-impure).',
        ],
        'deprecated-usage' => [
            'The code uses something that is deprecated.',
            'Switch to the replacement; the message or the @deprecated tag usually names it.',
        ],
        'undefined-variable' => [
            'The variable is not defined in this scope.',
            'Fix the variable name, or define the variable before it is used.',
        ],
        'value-range-mismatch' => [
            'The value can be outside the declared range.',
            'Validate or clamp the value before it is passed or returned, or correct the declared range.',
        ],
        'generic-template-drift' => [
            'Generic or template arguments drifted from the declared contract.',
            'Align template arguments at the source or tighten the declaration that introduced the mismatch.',
        ],
        self::NULLABLE_PROPAGATION => [
            'Nullable value reaches a non-null expectation.',
            'Guard against null or fix its source; accept null in the target only if null is valid in the domain.',
        ],
        'missing-type-declaration' => [
            'A symbol is missing an explicit type declaration.',
            'Add precise native/phpdoc type declarations on the reported symbol.',
        ],
        'undefined-member-from-inferred-type' => [
            'The inferred type does not define the accessed member.',
            'Correct the source type or guard before member access.',
        ],
        'invalid-offset-access' => [
            'The inferred container type does not define the accessed offset.',
            'Validate the container shape earlier or guard before reading the offset.',
        ],
        'array-shape-drift' => self::TYPE_MISMATCH_HINT,
        self::FALLBACK_KIND => self::FALLBACK_HINT,
    ];

    private const TYPE_MISMATCH_HINT = [
        'Static-analysis rule violation detected.',
        'Update code or type declarations so inferred and expected types align.',
    ];

    private const FALLBACK_HINT = [
        'Static-analysis rule violation detected.',
        'Fix the cause that the message names; the documentation of the error identifier explains the rule and the usual fixes.',
    ];

    private const FALLBACK_HINT_WITHOUT_IDENTIFIER = [
        'Static-analysis rule violation detected.',
        'Fix the cause that the message names.',
    ];

    /**
     * The first matching pattern wins. Patterns name identifier groups and suffixes where possible, so that new
     * identifiers of a known family are covered. Root cause and repair strategy are only given where an identifier
     * needs other advice than its kind.
     *
     * @var array<string, array{0: string, 1?: string, 2?: string}> identifier pattern => [kind, root cause, repair strategy]
     */
    private const IDENTIFIERS = [
        '/^phpstan\.parse$/' => ['syntax-error'],
        '/^phpstan\.internal$/' => ['phpstan-internal-error'],
        '/^phpstan\.reflection$/' => [
            'unresolvable-symbol',
            'PHPStan cannot resolve a symbol the code refers to; the result is incomplete.',
            'Make the symbol discoverable (autoloading, scanFiles, scanDirectories or a stub file) or fix its declaration, then re-run PHPStan.',
        ],
        '/^phpstan\.(?:dump|debug)/' => ['debug-output'],
        '/^ignore\.unmatched$/' => ['stale-ignore-noise'],
        '/^ignore\.unmatched(?:Line|Identifier)$/' => [
            'stale-ignore-noise',
            'A @phpstan-ignore comment does not match any error on its line.',
            'Remove the comment, or only the unmatched identifier; do not change types. If the issue has fixable: true, `phpstan analyse --fix` removes it.',
        ],
        '/^ignore\.count$/' => [
            'stale-ignore-noise',
            'An ignoreErrors entry expects another number of errors than PHPStan found.',
            'If the error occurs more often than expected, fix the new errors instead of raising count; if it occurs less often, lower count in the PHPStan config or baseline (`phpstan analyse --fix` does that if the issue has fixable: true).',
        ],
        '/^ignore\.noComment$/' => [
            'invalid-ignore-comment',
            'A @phpstan-ignore comment has no reason.',
            'Add the reason in parentheses after each ignored identifier.',
        ],
        '/^ignore\.allLineErrors$/' => [
            'invalid-ignore-comment',
            'A comment ignores every error on the line without naming them.',
            'Replace it with @phpstan-ignore, the error identifier and a reason in parentheses.',
        ],
        '/^ignore\./' => ['invalid-ignore-comment'],
        // strict-rules forbids empty() as such; that says nothing about null.
        '/^(?:nullCoalesce|isset|empty(?!\.notAllowed))\.|^nullsafe\.neverNull$/' => ['redundant-null-handling'],
        '/^nullsafe\./' => [
            'invalid-null-syntax',
            'PHP does not allow ?-> on the left side of an assignment or where a reference is needed.',
            'Check for null explicitly and use -> inside the check.',
        ],
        '/^nullableType\./' => [
            'invalid-null-syntax',
            'PHP does not allow a nullable mixed, void or never type.',
            'Remove the nullable modifier; mixed already includes null.',
        ],
        '/^parameter\.implicitlyNullable$/' => [
            'invalid-null-syntax',
            'A null default value makes the parameter implicitly nullable, which PHP 8.4 deprecates.',
            'Make the nullable type explicit, for example ?string $value = null.',
        ],
        '/[aA]lways(?:True|False)$|\.(?:alreadyNarrowedType|impossibleType)$/' => ['known-condition'],
        '/^throws\.unusedType$/' => [
            'throws-contract',
            'The @throws tag names an exception that is never thrown.',
            'Remove the exception from the @throws tag; use @throws void if none is left.',
        ],
        '/^missingType\.checkedException$/' => [
            'throws-contract',
            'A checked exception is thrown but not declared.',
            'Add the exception to the @throws tag, or catch and handle it.',
        ],
        '/\.(?:unusedType|nestedUnusedType|tooWideBool)$/' => ['too-wide-type'],
        '/^trait\.unused$/' => [
            'dead-code',
            'No analysed class uses this trait, so PHPStan does not check the code in it.',
            'Use the trait in an analysed class, or remove it if it is no longer needed.',
        ],
        '/^deadCode\./' => [
            'dead-code',
            'This code can never be executed.',
            'Remove it, or fix the control flow before it if it is meant to run.',
        ],
        '/\.(?:unused\w*|\w*[oO]verwritten|redundant|resultUnused|onlyWritten|neverRead)$/' => ['dead-code'],
        '/\.resultDiscarded$/' => ['discarded-result'],
        '/^void\.pure$/' => [
            'purity-contract',
            'The function returns void and has no side effect, so calling it does nothing.',
            'Return the computed value, add the missing side effect, or remove the function.',
        ],
        '/^(?:possiblyI|i)mpure\w*\.|^pure(?:Function|Method|PropertyHook)\.|^method\.impure/' => ['purity-contract'],
        '/[mM]issingOverride$/' => ['missing-override-attribute'],
        '/^finally\.deprecatedReturn$/' => [
            'deprecated-usage',
            'A return in a finally block overrides the result or the exception of the try block; PHP 8.6 deprecates it.',
            'Move the return out of the finally block.',
        ],
        // The attribute #[Deprecated] in the wrong place is not a use of deprecated code.
        '/\.\w*[dD]eprecated(?!Attribute$)/' => ['deprecated-usage'],
        '/^return\.missing$/' => ['missing-return'],
        '/^(?:class|interface|trait|function|constant|attribute)\.notFound$/' => ['unresolvable-symbol'],
        '/^variable\.undefined$/' => ['undefined-variable'],
        '/^missingType\b/' => ['missing-type-declaration'],
        '/^offsetAccess\b/' => ['invalid-offset-access'],
        '/^generics\b/' => ['generic-template-drift'],
        // The messages of these two quote code and name an offset in it, which would mislead the message heuristics.
        '/^phpDoc\.parseError$/' => [
            self::FALLBACK_KIND,
            'PHPStan cannot parse the value of a PHPDoc tag.',
            'Fix the syntax of the PHPDoc tag.',
        ],
        '/^regexp\.pattern$/' => [
            self::FALLBACK_KIND,
            'The regular expression is invalid.',
            'Fix the pattern; the message names the problem.',
        ],
    ];

    public static function kind(string $message, ?string $ruleIdentifier, SymbolContext $symbolContext): string
    {
        return self::classify($message, $ruleIdentifier, $symbolContext)[0];
    }

    public static function fixHint(string $message, ?string $ruleIdentifier, SymbolContext $symbolContext): FixHint
    {
        [, $rootCause, $repairStrategy] = self::classify($message, $ruleIdentifier, $symbolContext);

        return new FixHint($rootCause, $repairStrategy);
    }

    /**
     * Messages PHPStan reports without a file when the analysis itself failed.
     */
    public static function isCrashMessage(string $message): bool
    {
        return preg_match('/^(?:Internal error: |Child process |Some parallel worker jobs have not finished)/', $message) === 1;
    }

    /**
     * PHPStan reports an ignoreErrors entry that names no error instead of analysing any file.
     */
    public static function isInvalidIgnoreEntry(string $message): bool
    {
        return preg_match('/^Ignored error .+ is missing a message or an identifier\.$/s', $message) === 1;
    }

    /**
     * These messages quote the ignored error, so types and symbols in them do not belong to the reported problem.
     */
    public static function isIgnoreIssue(string $message, ?string $ruleIdentifier): bool
    {
        return str_starts_with($ruleIdentifier ?? '', 'ignore.')
            || preg_match('/^Ignored error(?: pattern)? /', $message) === 1;
    }

    /**
     * @return array{0: string, 1: string, 2: string} [kind, root cause, repair strategy]
     */
    private static function classify(string $message, ?string $ruleIdentifier, SymbolContext $symbolContext): array
    {
        $identifier = $ruleIdentifier ?? self::identifierFromMessage($message);

        if ($identifier !== null) {
            foreach (self::IDENTIFIERS as $pattern => $row) {
                if (preg_match($pattern, $identifier) === 1) {
                    [$rootCause, $repairStrategy] = self::KIND_HINTS[$row[0]] ?? self::FALLBACK_HINT;

                    return [$row[0], $row[1] ?? $rootCause, $row[2] ?? $repairStrategy];
                }
            }
        }

        $kind = self::kindFromMessage($message, $ruleIdentifier, $symbolContext->expectedType, $symbolContext->inferredType);

        [$rootCause, $repairStrategy] = match (true) {
            $kind !== self::FALLBACK_KIND => self::KIND_HINTS[$kind],
            $symbolContext->inferredType !== null => self::TYPE_MISMATCH_HINT,
            $ruleIdentifier === null => self::FALLBACK_HINT_WITHOUT_IDENTIFIER,
            default => self::FALLBACK_HINT,
        };

        return [$kind, $rootCause, $repairStrategy];
    }

    /**
     * PHPStan reports crashes and, when it does not know the config line, unmatched ignores as plain strings.
     */
    private static function identifierFromMessage(string $message): ?string
    {
        return match (true) {
            self::isCrashMessage($message) => 'phpstan.internal',
            !self::isIgnoreIssue($message, null) => null,
            str_ends_with($message, ' was not matched in reported errors.') => 'ignore.unmatched',
            str_contains($message, ' is expected to occur ') => 'ignore.count',
            default => null,
        };
    }

    /**
     * @return key-of<self::KIND_HINTS>
     */
    private static function kindFromMessage(string $message, ?string $ruleIdentifier, ?string $expectedType, ?string $inferredType): string
    {
        $haystack = strtolower(($ruleIdentifier ?? '') . ' ' . $message);

        return match (true) {
            self::isIgnoreIssue($message, $ruleIdentifier) => self::FALLBACK_KIND,
            preg_match('/\bundefined (?:static )?(?:method|property|constant)\b/', $haystack) === 1 => 'undefined-member-from-inferred-type',
            self::isRangeMismatch($expectedType, $inferredType) => 'value-range-mismatch',
            self::isGenericMismatch($message, $expectedType, $inferredType) => 'generic-template-drift',
            self::isNullableMismatch($message, $expectedType, $inferredType) => self::NULLABLE_PROPAGATION,
            str_contains($haystack, 'missing') && str_contains($haystack, 'type') => 'missing-type-declaration',
            str_contains($haystack, 'cannot call method')
                || str_contains($haystack, 'cannot access property')
                || preg_match('/^(?:method|staticMethod|property|staticProperty|classConstant)\.nonObject$/', $ruleIdentifier ?? '') === 1 => 'undefined-member-from-inferred-type',
            // Not the parameter name in "Parameter #2 $offset of function substr".
            preg_match('/(?<!\$)\boffset /', $haystack) === 1 => 'invalid-offset-access',
            str_contains($haystack, 'array{') || str_contains($haystack, 'array shape') => 'array-shape-drift',
            default => self::FALLBACK_KIND,
        };
    }

    /**
     * The types differ in nothing but int<...> and float<...> ranges or number literals.
     */
    private static function isRangeMismatch(?string $expectedType, ?string $inferredType): bool
    {
        if ($expectedType === null || $inferredType === null || preg_match('/\b(?:int|float)</', $expectedType . ' ' . $inferredType) !== 1) {
            return false;
        }

        $baseTypes = static fn (string $type): array => explode('|', (string) preg_replace(
            ['/(?<![\w.\'"])-?\d+\.\d+/', '/(?<![\w.\'"])-?\d+/'],
            ['float', 'int'],
            self::withoutRanges($type),
        ));

        return array_diff($baseTypes($inferredType), $baseTypes($expectedType)) === [];
    }

    private static function isGenericMismatch(string $message, ?string $expectedType, ?string $inferredType): bool
    {
        if (preg_match('/\btemplate type\b|@template\b/i', $message) === 1) {
            return true;
        }

        if ($expectedType === null || $inferredType === null || $expectedType === $inferredType) {
            return false;
        }

        $generic = '/[A-Za-z_\\\\][A-Za-z0-9_\\\\]*\s*<.+>/';

        return preg_match($generic, self::withoutRanges($expectedType)) === 1
            && preg_match($generic, self::withoutRanges($inferredType)) === 1;
    }

    /**
     * Null arrives where the target does not accept it. A nullable target that receives another wrong type is not meant.
     */
    private static function isNullableMismatch(string $message, ?string $expectedType, ?string $inferredType): bool
    {
        if ($inferredType === null) {
            return self::containsNullType($message);
        }

        return self::containsNullType($inferredType)
            && !self::containsNullType($expectedType ?? str_replace($inferredType, '', $message));
    }

    /**
     * Only null as a type, not as part of a class, member or variable name, a string literal or an array key.
     */
    private static function containsNullType(string $text): bool
    {
        return preg_match('/(?<![\\\\$\w:>\'"-])null(?![\\\\\w(:\'"-])(?! coalesc)/', $text) === 1;
    }

    private static function withoutRanges(string $type): string
    {
        return (string) preg_replace('/\b(int|float)<[^<>]*>/', '$1', $type);
    }
}
