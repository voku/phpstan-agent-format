<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Classification;

use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\FixHint;
use Voku\PhpstanAgentFormat\Support\TypeStrings;

/**
 * Single source of truth for the root-cause category and its repair hint.
 *
 * Decisions use the PHPStan identifier and the extracted types, never loose words in the message: a method called
 * `allNullOrString()` is not a nullability problem. A wrong hint costs an agent more than no hint, so everything that
 * is not certain falls back to IssueKind::OTHER.
 */
final class IssueClassifier
{
    private const MEMBER_GROUPS = ['method', 'staticMethod', 'property', 'staticProperty', 'classConstant'];
    private const CLASS_GROUPS = ['class', 'interface', 'trait', 'enum', 'attribute'];
    private const CONSTANT_RESULT_GROUPS = ['nullCoalesce', 'isset', 'empty'];
    private const CONSTANT_RESULT_NAMES = ['alreadyNarrowedType', 'impossibleType', 'impossibleHaystackValue', 'neverNull'];

    /** The group of these says something else than the rule: a policy of strict-rules and a missing @throws tag. */
    private const MISLEADING_GROUPS = ['empty.notAllowed', 'missingType.checkedException'];

    /** Declaration-vs-declaration conflicts: the types are both declared, no value is flowing. */
    private const DECLARATION_NAMES = ['phpDocType', 'nativeType'];
    private const OVERRIDE_RULES = ['method.childReturnType', 'method.childParameterType'];

    public function classifyIssue(AgentIssue $issue): string
    {
        return $this->classify($issue->ruleIdentifier, $issue->message, $issue->symbolContext->expectedType, $issue->symbolContext->inferredType);
    }

    public function classify(?string $identifier, string $message, ?string $expectedType, ?string $inferredType): string
    {
        [$group, $name] = array_pad(explode('.', $identifier ?? '', 2), 2, '');

        return match (true) {
            $identifier === 'phpstan.parse' => IssueKind::SYNTAX_ERROR,
            $identifier === 'phpstan.internal', $identifier === null && self::isCrash($message) => IssueKind::INTERNAL_ERROR,
            $identifier === 'phpstan.reflection', $name === 'notFound' && in_array($group, self::CLASS_GROUPS, true) => IssueKind::UNKNOWN_CLASS,
            $this->isStaleIgnore($group, $name, $message) => IssueKind::STALE_IGNORE,
            $this->isIgnoreCount($identifier, $message) => IssueKind::IGNORE_COUNT,
            in_array($identifier, self::MISLEADING_GROUPS, true) => IssueKind::OTHER,
            in_array($identifier, self::OVERRIDE_RULES, true) => IssueKind::INCOMPATIBLE_OVERRIDE,
            $this->isExtraArgument($identifier, $message) => IssueKind::EXTRA_ARGUMENTS,
            $group === 'missingType' => IssueKind::MISSING_TYPE,
            in_array($group, self::CONSTANT_RESULT_GROUPS, true),
            in_array($name, self::CONSTANT_RESULT_NAMES, true),
            // Also "leftAlwaysTrue" and "rightAlwaysFalse" of boolean operators.
            preg_match('/always(?:True|False)$/i', $name) === 1 => IssueKind::REDUNDANT_CONDITION,
            default => $this->classifyByTypes($group, $name, $message, $expectedType, $inferredType),
        };
    }

    public function hint(string $kind): FixHint
    {
        return match ($kind) {
            IssueKind::SYNTAX_ERROR => new FixHint(
                rootCauseSummary: 'PHP cannot parse this file. PHPStan hides all other errors until it can.',
                repairStrategySummary: 'Fix the syntax first and re-run PHPStan before touching anything else.',
            ),
            IssueKind::INTERNAL_ERROR => new FixHint(
                rootCauseSummary: 'PHPStan or one of its extensions crashed. All other errors are hidden.',
                repairStrategySummary: 'Do not change application code for this. Re-run with -v for the stack trace and report the crash, or raise --memory-limit if the message mentions memory.',
            ),
            IssueKind::UNKNOWN_CLASS => new FixHint(
                rootCauseSummary: 'PHPStan cannot find this class, so code that uses it is effectively unchecked.',
                repairStrategySummary: 'Fix the name or import. If the class exists, make it discoverable (dependency, autoload, scanFiles/scanDirectories). Re-run before fixing dependent errors.',
            ),
            IssueKind::UNTYPED_MIXED => new FixHint(
                rootCauseSummary: 'A value of type mixed has no usable type at its source.',
                repairStrategySummary: 'Type the source once (parameter, property, return type or PHPDoc) or validate the value where it enters the code. Do not cast or add @var at each use.',
            ),
            IssueKind::NULLABLE => new FixHint(
                rootCauseSummary: 'Nullable value reaches a non-null expectation.',
                repairStrategySummary: 'Handle null where the value is produced, or guard before use. Accept null in the target type only if null is valid there.',
            ),
            IssueKind::MISSING_TYPE => new FixHint(
                rootCauseSummary: 'A symbol is missing an explicit type declaration.',
                repairStrategySummary: 'Add the precise native or PHPDoc type (including iterable value types) derived from real usage, not a bare mixed or array.',
            ),
            IssueKind::VALUE_RANGE => new FixHint(
                rootCauseSummary: 'The value can be outside the declared range.',
                repairStrategySummary: 'Validate or clamp the value before it is used, or correct the declared range.',
            ),
            IssueKind::GENERIC_DRIFT => new FixHint(
                rootCauseSummary: 'Generic or template arguments drifted from the declared contract.',
                repairStrategySummary: 'Align key, value or template types where the value is built, or correct the declaration if that is what is wrong.',
            ),
            IssueKind::SHAPE_DRIFT => new FixHint(
                rootCauseSummary: 'The array does not match the declared array shape.',
                repairStrategySummary: 'Build the array with the declared keys and value types, or correct the declared shape if the data is right.',
            ),
            IssueKind::UNDEFINED_MEMBER => new FixHint(
                rootCauseSummary: 'The inferred type does not define the accessed member.',
                repairStrategySummary: 'Check the member name and the receiver type. Correct the type at its source or narrow the receiver before access.',
            ),
            IssueKind::INVALID_OFFSET => new FixHint(
                rootCauseSummary: 'The inferred container type does not define the accessed offset.',
                repairStrategySummary: 'Declare the real array shape at the source, or check that the key exists before reading it.',
            ),
            IssueKind::REDUNDANT_CONDITION => new FixHint(
                rootCauseSummary: 'PHPStan proves that this check always has the same result.',
                repairStrategySummary: 'Remove the dead check or branch. If it guards real runtime input, correct the declared type that makes it look certain. In a trait or a class that others extend, code that PHPStan does not see can need the check: then keep it and say so.',
            ),
            // PHPStan uses one rule for both cases, and a list by file names only the rule: the hint has to tell them apart.
            IssueKind::INCOMPATIBLE_OVERRIDE => new FixHint(
                rootCauseSummary: 'The types of an overriding method do not fit the method of the parent class or interface.',
                repairStrategySummary: 'If the message says "should be", PHP accepts the method: correct the PHPDoc or what the method returns. Do not add native types if others can override the method, because their classes would no longer load. If it says "is not" or "does not match", PHP rejects the method: use the native type of the parent.',
            ),
            IssueKind::EXTRA_ARGUMENTS => new FixHint(
                rootCauseSummary: 'The call passes more arguments than the method declares.',
                repairStrategySummary: 'If the call passes too many arguments, drop the extra ones, but first check the classes that implement or override the method: if one of them uses the argument, keep the call and say so. Do not add parameters if others can override the method, because their classes would no longer load.',
            ),
            IssueKind::STALE_IGNORE => new FixHint(
                rootCauseSummary: 'An ignore rule no longer matches any reported error.',
                repairStrategySummary: 'Delete the stale ignore comment, ignoreErrors entry or baseline entry.',
            ),
            IssueKind::IGNORE_COUNT => new FixHint(
                rootCauseSummary: 'An ignored error occurs more or less often than its ignoreErrors or baseline entry says.',
                repairStrategySummary: 'If it occurs more often, fix the new errors instead of raising the count. If it occurs less often, lower the count.',
            ),
            default => new FixHint(
                rootCauseSummary: 'No specific root-cause category for this rule.',
                repairStrategySummary: 'Follow the PHPStan message and the documentation of the rule identifier.',
            ),
        };
    }

    private function classifyByTypes(string $group, string $name, string $message, ?string $expectedType, ?string $inferredType): string
    {
        if ($inferredType !== null && !in_array($name, self::DECLARATION_NAMES, true)) {
            // For an offset the inferred type is the container: mixed values in a known array do not explain a missing key.
            $isUntyped = $group === 'offsetAccess' ? TypeStrings::isMixed($inferredType) : TypeStrings::mentionsMixed($inferredType);
            if ($isUntyped && ($expectedType === null || !TypeStrings::mentionsMixed($expectedType))) {
                return IssueKind::UNTYPED_MIXED;
            }

            if (TypeStrings::hasNull($inferredType) && ($expectedType === null || !TypeStrings::acceptsNull($expectedType))) {
                return IssueKind::NULLABLE;
            }
        }

        return match (true) {
            $group === 'offsetAccess' => IssueKind::INVALID_OFFSET,
            $this->isUndefinedMember($group, $name, $message) => IssueKind::UNDEFINED_MEMBER,
            $expectedType !== null && $inferredType !== null && TypeStrings::differOnlyInRange($expectedType, $inferredType) => IssueKind::VALUE_RANGE,
            $expectedType !== null && $inferredType !== null && TypeStrings::hasShape($expectedType) => IssueKind::SHAPE_DRIFT,
            $group === 'generics', str_contains(strtolower($name), 'templatetype') => IssueKind::GENERIC_DRIFT,
            $expectedType !== null
                && $inferredType !== null
                && $expectedType !== $inferredType
                && TypeStrings::isGeneric($expectedType)
                && TypeStrings::isGeneric($inferredType) => IssueKind::GENERIC_DRIFT,
            default => IssueKind::OTHER,
        };
    }

    /**
     * PHPStan reports some crashes as plain text without an identifier.
     */
    public static function isCrash(string $message): bool
    {
        return preg_match('/^(?:Internal error: |Child process |Some parallel worker jobs have not finished)/', $message) === 1;
    }

    /**
     * These messages quote the ignored error, so its types and symbols do not belong to the reported problem.
     */
    public static function quotesIgnoredError(?string $identifier, string $message): bool
    {
        return str_starts_with($identifier ?? '', 'ignore.') || preg_match('/^Ignored error(?: pattern)? /', $message) === 1;
    }

    private function isIgnoreCount(?string $identifier, string $message): bool
    {
        return $identifier === 'ignore.count'
            || ($identifier === null && preg_match('/^Ignored error pattern .+ is expected to occur \d+ times?, but occurred /s', $message) === 1);
    }

    /**
     * Only methods: nobody can override a function, and a constructor can have other parameters than its parent.
     */
    private function isExtraArgument(?string $identifier, string $message): bool
    {
        return $identifier === 'arguments.count'
            && preg_match('/^(?:Static method|Method) .+(?<!::__construct)\(\) invoked with (\d+) parameters?, (?:\d+-)?(\d+) required\.$/i', $message, $counts) === 1
            && (int) $counts[1] > (int) $counts[2];
    }

    private function isStaleIgnore(string $group, string $name, string $message): bool
    {
        if ($group === 'ignore') {
            return str_starts_with($name, 'unmatched');
        }

        return $group === '' && preg_match('/^Ignored error pattern .+ was not matched in reported errors/s', $message) === 1;
    }

    private function isUndefinedMember(string $group, string $name, string $message): bool
    {
        if (in_array($group, self::MEMBER_GROUPS, true)) {
            return $name === 'notFound' || $name === 'nonObject';
        }

        // Reports without identifiers (other tools, very old exports).
        return $group === '' && preg_match('/^(?:Call to an undefined (?:static )?method|Access to an undefined (?:static )?property|Cannot call method|Cannot access property)\b/', $message) === 1;
    }
}
