<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use ReflectionClassConstant;
use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Support\IssueClassifier;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class IssueClassifierTest
{
    private const STACK_TRACE_HELP = "\n\nRun PHPStan with -v option and post the stack trace to:\nhttps://github.com/phpstan/phpstan/issues/new?template=Bug_report.yaml\n";

    /**
     * Message formats of PHPStan 2.4.1 and phpstan-strict-rules 2.1.3, with made-up symbols and paths.
     *
     * @var list<array{0: ?string, 1: string, 2: string, 3: string}> [identifier, message, kind, part of the repair strategy]
     */
    private const CASES = [
        // null that is superfluous, not missing
        ['nullCoalesce.variable', 'Variable $s on left side of ?? always exists and is not nullable.', 'redundant-null-handling', 'remove the redundant operator'],
        ['nullCoalesce.variable', 'Variable $undef on left side of ?? is never defined.', 'redundant-null-handling', 'fix the variable or offset name'],
        ['nullCoalesce.offset', "Offset 'b' on array{a: int} on left side of ?? does not exist.", 'redundant-null-handling', 'fix the variable or offset name'],
        ['isset.variable', 'Variable $s in isset() always exists and is not nullable.', 'redundant-null-handling', 'remove the redundant operator'],
        ['nullsafe.neverNull', 'Using nullsafe method call on non-nullable type Gap\P. Use -> instead.', 'redundant-null-handling', 'remove the redundant operator'],
        ['identical.alwaysFalse', 'Strict comparison using === between string and null will always evaluate to false.', 'known-condition', 'Remove the redundant check'],
        ['notIdentical.alwaysTrue', 'Strict comparison using !== between string and null will always evaluate to true.', 'known-condition', 'Remove the redundant check'],
        ['function.impossibleType', 'Call to function is_null() with string will always evaluate to false.', 'known-condition', 'Remove the redundant check'],
        ['function.alreadyNarrowedType', 'Call to function is_string() with string will always evaluate to true.', 'known-condition', 'Remove the redundant check'],
        ['booleanAnd.leftAlwaysTrue', 'Left side of && is always true.', 'known-condition', 'Remove the redundant check'],
        ['return.unusedType', 'Method Gap\Nulls::neverNull() never returns null so it can be removed from the return type.', 'too-wide-type', 'Narrow the declared type'],
        ['property.unusedType', 'Property Gap\Nulls::$prop (string|null) is never assigned null so it can be removed from the property type.', 'too-wide-type', 'Narrow the declared type'],
        ['return.tooWideBool', 'Method Gap\Child::bool2() never returns false so the return type can be changed to true.', 'too-wide-type', 'Narrow the declared type'],
        ['nullsafe.assign', 'Nullsafe operator cannot be on left side of assignment.', 'invalid-null-syntax', 'use -> inside the check'],
        ['nullableType.mixed', 'Type mixed cannot be part of a nullable type declaration.', 'invalid-null-syntax', 'Remove the nullable modifier'],
        ['empty.notAllowed', 'Construct empty() is not allowed. Use more strict comparison.', 'same-rule-same-symbol', 'Fix the cause that the message names'],

        // code without effect
        ['variable.unused', 'Variable $x is never read.', 'dead-code', 'otherwise remove the code'],
        ['assign.overwritten', 'Value assigned to variable $z is never read before being overwritten.', 'dead-code', 'otherwise remove the code'],
        ['method.unusedParameter', 'Method Gap\Child::unusedP() has an unused parameter $b.', 'dead-code', 'an underscore prefix marks'],
        ['function.resultUnused', 'Call to function strlen() on a separate line has no effect.', 'dead-code', 'Use the value'],
        ['trait.unused', 'Trait Gap\NeverUsed is used zero times and is not analysed.', 'dead-code', 'Use the trait in an analysed class'],
        ['deadCode.unreachable', 'Unreachable statement - code above always terminates.', 'dead-code', 'fix the control flow before it'],
        ['function.resultDiscarded', 'Call to function Gap\nd() on a separate line discards return value.', 'discarded-result', 'Use the return value'],

        // contracts of a declaration
        ['return.missing', 'Method Gap\More::missing() should return int but return statement is missing.', 'missing-return', 'Add the missing return or throw'],
        ['method.missingOverride', 'Method Gap\Child::n() overrides method Gap\Base::n() but is missing the #[\Override] attribute.', 'missing-override-attribute', 'Add #[\Override]'],
        ['impure.functionCall', 'Impure call to function rand() in pure method Gap\Child::pureOne().', 'purity-contract', 'Remove the side effect'],
        ['impureMethod.pure', 'Method Gap\More2::add() is marked as impure but does not have any side effects.', 'purity-contract', 'correct or remove the purity tag'],
        ['void.pure', 'Method Gap\More::pv() returns void but does not have any side effects.', 'purity-contract', 'Return the computed value'],
        ['throws.unusedType', "Method Gap\Child::n() has RuntimeException in PHPDoc @throws tag but it's not thrown.", 'throws-contract', 'Remove the exception from the @throws tag'],
        ['missingType.checkedException', "Function Gap\rfunc() throws checked exception InvalidArgumentException but it's missing from the PHPDoc @throws tag.", 'throws-contract', 'Add the exception to the @throws tag'],
        ['method.deprecated', 'Call to deprecated method getUser() of class UserRepository.', 'deprecated-usage', 'Switch to the replacement'],

        // symbols and types that are only shown
        ['class.notFound', 'Instantiated class Gap\NoClass not found.', 'unresolvable-symbol', 'Check the spelling'],
        ['constant.notFound', 'Constant NOCONST not found.', 'unresolvable-symbol', 'Check the spelling'],
        ['phpstan.dumpType', 'Dumped type: string|null', 'debug-output', 'remove the call'],
        ['phpstan.debugScope', '$s (Yes): string|null', 'debug-output', 'remove the call'],

        // null that arrives where it is not accepted
        ['argument.type', 'Parameter #1 $s of method Gap\Nulls::takes() expects string, string|null given.', 'nullable-propagation', 'Guard against null or fix its source'],
        ['method.nonObject', 'Cannot call method m() on Gap\P|null.', 'nullable-propagation', 'Guard against null or fix its source'],
        ['return.type', 'Method Gap\A::f() should return string but returns null.', 'nullable-propagation', 'Guard against null or fix its source'],
        ['return.type', 'Method Gap\A::f() should return string|null but returns int.', 'same-rule-same-symbol', 'Update code or type declarations'],
        ['assign.propertyType', 'Property Gap\A::$p (int|null) does not accept string|null.', 'same-rule-same-symbol', 'Update code or type declarations'],

        // names and literals that only look like a keyword
        ['method.notFound', 'Call to an undefined method Gap\NullLogger::log().', 'undefined-member-from-inferred-type', 'guard before member access'],
        ['method.notFound', 'Call to an undefined method Gap\TemplateRenderer::render().', 'undefined-member-from-inferred-type', 'guard before member access'],
        ['argument.type', 'Parameter #1 $logger of method Gap\A::f() expects Gap\Null\Logger, string given.', 'same-rule-same-symbol', 'Update code or type declarations'],
        ['return.type', "Method Gap\A::f() should return int but returns 'null'.", 'same-rule-same-symbol', 'Update code or type declarations'],
        ['return.type', 'Method Gap\P2::ignoreBoth() should return string but returns int.', 'same-rule-same-symbol', 'Update code or type declarations'],
        ['return.type', 'Method Gap\P2::baseline() should return string but returns int.', 'same-rule-same-symbol', 'Update code or type declarations'],
        ['argument.type', 'Parameter #2 $offset of function substr expects int, string given.', 'same-rule-same-symbol', 'Update code or type declarations'],
        ['variable.undefined', 'Undefined variable: $foo', 'undefined-variable', 'Fix the variable name'],
        ['ternary.shortNotAllowed', 'Short ternary operator is not allowed. Use null coalesce operator if applicable or consider using long ternary.', 'same-rule-same-symbol', 'Fix the cause that the message names'],
        ['phpDoc.parseError', 'PHPDoc tag @param has invalid value (int|& $value): Unexpected token "&", expected type at offset 18 on line 2', 'same-rule-same-symbol', 'Fix the syntax of the PHPDoc tag'],
        ['phpDoc.parseError', "PHPDoc tag @param has invalid value (array{a: int|null \$value): Unexpected token \"\$value\", expected '}' at offset 29 on line 1", 'same-rule-same-symbol', 'Fix the syntax of the PHPDoc tag'],
        ['regexp.pattern', 'Regex pattern is invalid: Compilation failed: missing closing parenthesis at offset 5 in pattern: ~(null~', 'same-rule-same-symbol', 'Fix the pattern'],
        ['array.offsetOverwritten', "Offset 'x' of array assigned to variable \$a is never read before being overwritten.", 'dead-code', 'otherwise remove the code'],
        ['mixin.nonObject', 'PHPDoc tag @mixin contains non-object type int.', 'same-rule-same-symbol', 'Fix the cause that the message names'],
        ['clone.nonObject', 'Cannot clone non-object variable $i of type int.', 'same-rule-same-symbol', 'Fix the cause that the message names'],
        ['finally.deprecatedReturn', 'Returning from a finally block is deprecated in PHP 8.6.', 'deprecated-usage', 'Move the return out of the finally block'],

        // ranges are not generics
        ['argument.type', 'Parameter #1 $n of method Gap\Child::tk() expects int<0, 5>, int<0, 10> given.', 'value-range-mismatch', 'clamp the value'],
        ['argument.type', 'Parameter #1 $n of method Gap\Child::tk() expects int<0, 5>, int given.', 'value-range-mismatch', 'clamp the value'],
        ['argument.type', 'Parameter #1 $n of method Gap\Child::tk() expects int<0, 5>, -1 given.', 'value-range-mismatch', 'clamp the value'],
        ['return.type', 'Method Gap\Shape::fl() should return float<0.0, 1.0> but returns float<0.0, 1.5>.', 'value-range-mismatch', 'clamp the value'],
        ['argument.type', 'Parameter #1 $n of method Gap\Child::tk() expects int<0, 5>, string given.', 'same-rule-same-symbol', 'Update code or type declarations'],
        ['argument.type', 'Parameter #1 $n of method Gap\Child::tk() expects int<0, 5>, int<0, 5>|null given.', 'nullable-propagation', 'Guard against null or fix its source'],
        ['return.type', 'Function f() should return array<int, string> but returns array<string, int>.', 'generic-template-drift', 'Align template arguments'],
        ['argument.templateType', 'Unable to resolve the template type T in call to function f', 'generic-template-drift', 'Align template arguments'],

        // ignores
        ['ignore.unmatched', 'Ignored error pattern #nope# in path /app/src/Ig.php was not matched in reported errors.', 'stale-ignore-noise', 'Remove the entry from the PHPStan config or baseline'],
        [null, 'Ignored error pattern #never matches# was not matched in reported errors.', 'stale-ignore-noise', 'Remove the entry from the PHPStan config or baseline'],
        [null, 'Ignored error "Foo has null." was not matched in reported errors.', 'stale-ignore-noise', 'Remove the entry from the PHPStan config or baseline'],
        ['ignore.count', 'Ignored error pattern #should return int but returns string# in path /app/src/Ig2.php is expected to occur 1 time, but occurred 2 times.', 'stale-ignore-noise', 'fix the new errors instead of raising count'],
        ['ignore.unmatchedLine', 'No error to ignore is reported on line 12.', 'stale-ignore-noise', 'Remove the comment'],
        ['ignore.unmatchedIdentifier', 'No error with identifier return.type is reported on line 9.', 'stale-ignore-noise', 'only the unmatched identifier'],
        ['ignore.noComment', 'Ignore with identifier return.type has no comment.', 'invalid-ignore-comment', 'Add the reason in parentheses'],
        ['ignore.allLineErrors', 'Ignoring all errors on a line is not allowed.', 'invalid-ignore-comment', 'Replace it with @phpstan-ignore'],
        ['ignore.parseError', 'Parse error in @phpstan-ignore: Unexpected end, unclosed opening parenthesis', 'invalid-ignore-comment', 'Fix the comment syntax'],

        // results that hide other errors
        ['phpstan.parse', "Syntax error, unexpected '}', expecting ';' on line 3", 'syntax-error', 'Fix the PHP syntax first'],
        ['phpstan.internal', 'Internal error: boom', 'phpstan-internal-error', 'Do not change application code'],
        ['phpstan.reflection', 'Reflection error: Gap\NoSuchParent not found.', 'unresolvable-symbol', 'Make the symbol discoverable'],
        [null, 'Internal error: boom while analysing file /app/src/Ig2.php' . self::STACK_TRACE_HELP, 'phpstan-internal-error', 'Do not change application code'],
        [null, 'Child process error: PHPStan process crashed because it reached configured PHP memory limit: 128M', 'phpstan-internal-error', '--memory-limit'],
        [null, 'Some parallel worker jobs have not finished.', 'phpstan-internal-error', 'Do not change application code'],

        // no advice about types without a type
        [null, 'Global configuration is invalid.', 'same-rule-same-symbol', 'Fix the cause that the message names.'],
        [null, "Ignored error {'path':'src/missing type.php'} is missing a message or an identifier.", 'same-rule-same-symbol', 'Fix the cause that the message names.'],
        ['arguments.count', 'Method Gap\More::nf() invoked with 1 parameter, 0 required.', 'same-rule-same-symbol', 'Fix the cause that the message names'],
        ['assign.propertyType', 'Property Gap\More::$w (int) does not accept string.', 'same-rule-same-symbol', 'Update code or type declarations'],

        // unchanged heuristics
        ['missingType.property', 'Property Foo::$bar has no type specified.', 'missing-type-declaration', 'type declarations on the reported symbol'],
        ['method.nonObject', 'Cannot call method trim() on string.', 'undefined-member-from-inferred-type', 'guard before member access'],
        ['staticMethod.nonObject', 'Cannot call static method trim() on int.', 'undefined-member-from-inferred-type', 'guard before member access'],
        ['property.nonObject', 'Cannot access property $foo on int.', 'undefined-member-from-inferred-type', 'guard before member access'],
        ['staticProperty.nonObject', 'Cannot access static property $foo on int.', 'undefined-member-from-inferred-type', 'guard before member access'],
        ['classConstant.nonObject', 'Cannot access constant FOO on mixed.', 'undefined-member-from-inferred-type', 'guard before member access'],
        ['offsetAccess.nonOffsetAccessible', "Cannot access offset 'a' on mixed.", 'invalid-offset-access', 'guard before reading the offset'],
        ['return.type', 'Function f() should return array{foo: int} but returns array{foo: string}.', 'array-shape-drift', 'Update code or type declarations'],
    ];

    /**
     * Identifiers of PHPStan 2.4.1 and its extensions, one for each alternative in the table of IssueClassifier.
     *
     * @var array<string, list<string>> kind => identifiers
     */
    private const IDENTIFIER_SAMPLE = [
        'syntax-error' => ['phpstan.parse'],
        'phpstan-internal-error' => ['phpstan.internal'],
        'unresolvable-symbol' => ['phpstan.reflection', 'class.notFound', 'interface.notFound', 'trait.notFound', 'function.notFound', 'constant.notFound', 'attribute.notFound'],
        'debug-output' => ['phpstan.dumpType', 'phpstan.dumpPhpDocType', 'phpstan.dumpNativeType', 'phpstan.debugScope'],
        'stale-ignore-noise' => ['ignore.unmatched', 'ignore.unmatchedLine', 'ignore.unmatchedIdentifier', 'ignore.count'],
        'invalid-ignore-comment' => ['ignore.noComment', 'ignore.allLineErrors', 'ignore.parseError'],
        'redundant-null-handling' => ['nullCoalesce.expr', 'nullCoalesce.unnecessary', 'isset.property', 'empty.offset', 'nullsafe.neverNull'],
        'invalid-null-syntax' => ['nullsafe.byRef', 'nullableType.void', 'parameter.implicitlyNullable'],
        'known-condition' => ['if.alwaysTrue', 'booleanOr.rightAlwaysFalse', 'method.alreadyNarrowedType', 'staticMethod.impossibleType'],
        'throws-contract' => ['throws.unusedType', 'missingType.checkedException'],
        'too-wide-type' => ['parameterByRef.unusedType', 'return.nestedUnusedType', 'property.tooWideBool'],
        'dead-code' => [
            'trait.unused', 'deadCode.unreachable', 'label.unused', 'closure.unusedUse', 'constructor.unusedParameter', 'assign.unusedFlow', 'foreach.unusedValue',
            'array.unusedOffset', 'array.offsetOverwritten', 'foreach.keyOverwritten', 'foreach.valueOverwritten', 'postInc.overwritten', 'assign.redundant', 'expr.resultUnused', 'property.onlyWritten', 'property.neverRead',
        ],
        'discarded-result' => ['method.resultDiscarded'],
        'purity-contract' => [
            'void.pure', 'impure.echo', 'possiblyImpure.methodCall', 'impureFunction.pure', 'impurePropertyHook.pure', 'pureFunction.void',
            'pureMethod.parameterByRef', 'purePropertyHook.void', 'method.impure', 'method.impureOverridePureUnlessCallable',
        ],
        'missing-override-attribute' => ['classConstant.missingOverride', 'enum.caseMissingOverride'],
        'deprecated-usage' => ['class.extendsDeprecatedClass', 'class.toStringDeprecated', 'finally.deprecatedReturn', 'generics.deprecatedClassBound'],
        'missing-return' => ['return.missing'],
        'undefined-variable' => ['variable.undefined'],
        'missing-type-declaration' => ['missingType.iterableValue', 'missingType.generics'],
        'invalid-offset-access' => ['offsetAccess.notFound'],
        'generic-template-drift' => ['generics.notSubtype'],
        // siblings of the families above that need other advice
        'same-rule-same-symbol' => ['empty.notAllowed', 'class.deprecatedAttribute', 'property.neverWritten', 'throws.notThrowable', 'foreach.keyOverwrite', 'phpDoc.parseError', 'regexp.pattern', 'new.nonObject'],
    ];

    public static function run(): void
    {
        self::assertMessagesGetTheirKindAndHint();
        self::assertIdentifiersGetTheirKind();
    }

    private static function assertMessagesGetTheirKindAndHint(): void
    {
        foreach (self::CASES as [$identifier, $message, $kind, $repairStrategy]) {
            $cluster = self::cluster($identifier, $message);
            $label = sprintf('%s "%s"', $identifier ?? 'no identifier', $message);

            TestCase::assertSame($kind, $cluster['kind'], 'Unexpected cluster kind for ' . $label);
            TestCase::assertTrue(
                str_contains($cluster['repairStrategySummary'], $repairStrategy),
                sprintf('Unexpected repair strategy for %s: %s', $label, $cluster['repairStrategySummary']),
            );
            TestCase::assertSame($cluster['repairStrategySummary'], $cluster['representativeIssues'][0]['repairStrategySummary'], 'Cluster and issue must give the same advice for ' . $label);
            TestCase::assertSame(
                $kind === 'nullable-propagation',
                in_array('nullable-propagation', array_column($cluster['representativeIssues'][0]['contextTrace']['hops'], 'kind'), true),
                'The nullable-propagation hop belongs to that cluster kind only: ' . $label,
            );
        }
    }

    private static function assertIdentifiersGetTheirKind(): void
    {
        $identifiers = [];
        foreach (self::IDENTIFIER_SAMPLE as $kind => $sample) {
            foreach ($sample as $identifier) {
                TestCase::assertSame($kind, self::cluster($identifier, 'Message.')['kind'], 'Unexpected cluster kind for ' . $identifier);
                $identifiers[] = $identifier;
            }
        }

        /** @var array<string, array{0: string, 1?: string, 2?: string}> $patterns */
        $patterns = (new ReflectionClassConstant(IssueClassifier::class, 'IDENTIFIERS'))->getValue();
        foreach (array_keys($patterns) as $pattern) {
            TestCase::assertTrue(preg_grep($pattern, $identifiers) !== [], 'The table has a pattern without a known identifier: ' . $pattern);
        }
    }

    /**
     * @return array{
     *   kind: string,
     *   repairStrategySummary: string,
     *   representativeIssues: non-empty-list<array{repairStrategySummary: string, contextTrace: array{hops: list<array{kind: string}>}}>
     * }
     */
    private static function cluster(?string $identifier, string $message): array
    {
        $payload = $identifier === null
            ? ['files' => [], 'errors' => [$message]]
            : ['files' => ['/app/src/Foo.php' => ['messages' => [['message' => $message, 'line' => 1, 'identifier' => $identifier]]]], 'errors' => []];

        /** @var array{
         *   clusters: non-empty-list<array{
         *     kind: string,
         *     repairStrategySummary: string,
         *     representativeIssues: non-empty-list<array{repairStrategySummary: string, contextTrace: array{hops: list<array{kind: string}>}}>
         *   }>
         * } $decoded
         */
        $decoded = json_decode((new AgentErrorFormatter(['outputMode' => 'json']))->formatPhpstanJsonExport($payload), true, 512, JSON_THROW_ON_ERROR);

        return $decoded['clusters'][0];
    }
}
