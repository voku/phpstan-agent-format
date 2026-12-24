<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

/**
 * Real PHPStan messages. A wrong category gives an agent wrong repair advice, which is worse than none.
 */
final class IssueClassificationTest
{
    private const CASES = [
        // identifier, message, kind, inferred type
        ['argument.type', 'Parameter #1 $string of function strlen expects string, string|null given.', 'nullable-propagation', 'string|null'],
        ['argument.type', 'Parameter #1 $user of method App\Mailer::send() expects App\User, App\User|null given.', 'nullable-propagation', 'App\User|null'],
        ['method.nonObject', 'Cannot call method getName() on App\User|null.', 'nullable-propagation', 'App\User|null'],
        ['return.type', 'Method App\Repo::find() should return App\User but returns App\User|null.', 'nullable-propagation', 'App\User|null'],
        ['return.type', 'Method App\Repo::count() should return int<1, max> but returns mixed.', 'untyped-mixed-value', 'mixed'],
        ['argument.type', 'Parameter #1 $value of function trim expects string, mixed given.', 'untyped-mixed-value', 'mixed'],
        ['method.nonObject', 'Cannot call method getName() on mixed.', 'untyped-mixed-value', 'mixed'],
        ['offsetAccess.nonOffsetAccessible', "Cannot access offset 'price' on mixed.", 'untyped-mixed-value', 'mixed'],
        ['binaryOp.invalid', 'Binary operation "*" between mixed and int results in an error.', 'untyped-mixed-value', 'mixed'],
        ['cast.string', 'Cannot cast mixed to string.', 'untyped-mixed-value', 'mixed'],
        ['return.type', 'Method App\Config::all() should return array<string, mixed> but returns array<int, mixed>.', 'generic-template-drift', 'array<int, mixed>'],
        ['return.type', 'Method App\Config::shape() should return array{foo: int} but returns array{foo: string}.', 'array-shape-drift', 'array{foo: string}'],
        ['return.type', 'Method App\Config::shape() should return array{foo: int} but returns array{mixed: string, mixed?: int}.', 'array-shape-drift', 'array{mixed: string, mixed?: int}'],
        ['return.type', 'Method App\Config::shape() should return array{foo: int} but returns array{foo: mixed}.', 'untyped-mixed-value', 'array{foo: mixed}'],
        ['nullCoalesce.variable', 'Variable $value on left side of ?? always exists and is not nullable.', 'redundant-condition', null],
        ['function.alreadyNarrowedType', 'Call to function is_string() with string will always evaluate to true.', 'redundant-condition', null],
        ['identical.alwaysFalse', 'Strict comparison using === between int and null will always evaluate to false.', 'redundant-condition', null],
        ['method.notFound', 'Call to an undefined method App\User::nullable().', 'undefined-member-from-inferred-type', null],
        ['offsetAccess.notFound', "Offset 'foo' does not exist on array{bar: int}.", 'invalid-offset-access', 'array{bar: int}'],
        ['offsetAccess.notFound', "Offset 'foo' does not exist on array{bar: mixed}.", 'invalid-offset-access', 'array{bar: mixed}'],
        ['offsetAccess.notFound', "Offset 'foo' does not exist on array<string, int>|mixed.", 'untyped-mixed-value', 'array<string, int>|mixed'],
        ['class.notFound', 'Call to method send() on an unknown class App\Maler.', 'unknown-class', null],
        ['missingType.iterableValue', 'Method App\Repo::all() return type has no value type specified in iterable type array.', 'missing-type-declaration', null],
        ['phpstan.parse', "Syntax error, unexpected ';' on line 3", 'syntax-error', null],
        ['phpstan.internal', 'Internal error: boom while analysing file /project/src/Example.php', 'phpstan-internal-error', null],
        ['phpstan.reflection', 'Reflection error: App\User not found.', 'unknown-class', null],
        ['attribute.notFound', 'Attribute class App\Route does not exist.', 'unknown-class', null],
        ['booleanAnd.leftAlwaysTrue', 'Left side of && is always true.', 'redundant-condition', null],
        ['logicalOr.rightAlwaysFalse', 'Right side of or is always false.', 'redundant-condition', null],
        ['method.childReturnType', 'Return type (void) of method App\Queue::insert() should be compatible with return type (true) of method SplPriorityQueue<int, mixed>::insert()', 'incompatible-override', null],
        ['method.childReturnType', 'Return type mixed of method App\Cache::set() is not covariant with return type bool of method Psr\SimpleCache\CacheInterface::set().', 'incompatible-override', null],
        ['method.childParameterType', 'Parameter #1 $id (int<1, 5>) of method App\Repo::find() should be contravariant with parameter $id (int) of method App\Finder::find()', 'incompatible-override', null],
        ['method.childParameterType', 'Parameter #1 $id (int) of method App\Repo::find() is not contravariant with parameter #1 $id (mixed) of method App\Finder::find().', 'incompatible-override', null],
        ['arguments.count', 'Method App\Markdown::identifyHr() invoked with 3 parameters, 1 required.', 'extra-arguments', null],
        ['arguments.count', 'Method App\Mock::ignore() invoked with 2 parameters, 0-1 required.', 'extra-arguments', null],
        ['arguments.count', 'Static method App\Mock::reset() invoked with 1 parameter, 0 required.', 'extra-arguments', null],
        // Missing arguments crash at runtime, nobody can override a function or a closure, and constructors can differ.
        ['arguments.count', 'Method App\Markdown::identifyHr() invoked with 1 parameter, 2 required.', 'same-rule-same-symbol', null],
        ['arguments.count', 'Method App\Mock::ignore() invoked with 1 parameter, 2-3 required.', 'same-rule-same-symbol', null],
        ['arguments.count', 'Method App\Mock::log() invoked with 1 parameter, at least 2 required.', 'same-rule-same-symbol', null],
        ['arguments.count', 'Function f invoked with 3 parameters, 1 required.', 'same-rule-same-symbol', null],
        ['arguments.count', 'Closure invoked with 1 parameter, 0 required.', 'same-rule-same-symbol', null],
        ['arguments.count', 'Class App\User constructor invoked with 2 parameters, 1 required.', 'same-rule-same-symbol', null],
        ['arguments.count', 'Method App\User::__construct() invoked with 2 parameters, 1 required.', 'same-rule-same-symbol', null],
        ['arguments.count', 'Method App\User::__Construct() invoked with 1 parameter, 0 required.', 'same-rule-same-symbol', null],
        // A range is not a generic type.
        ['argument.type', 'Parameter #1 $page of function f expects int<1, 5>, int<0, 9> given.', 'value-range-mismatch', 'int<0, 9>'],
        ['argument.type', 'Parameter #1 $page of function f expects int<1, max>, int given.', 'value-range-mismatch', 'int'],
        ['argument.type', 'Parameter #1 $page of function f expects int<1, max>, 0 given.', 'value-range-mismatch', '0'],
        ['argument.type', 'Parameter #1 $rate of function f expects float<0.0, 1.5>, float<0.0, 9.5> given.', 'value-range-mismatch', 'float<0.0, 9.5>'],
        ['argument.type', 'Parameter #1 $page of function f expects int<1, 5>, string given.', 'same-rule-same-symbol', 'string'],
        ['argument.type', 'Parameter #1 $page of function f expects int<1, 5>, float<0.0, 1.5> given.', 'same-rule-same-symbol', 'float<0.0, 1.5>'],
        ['argument.type', "Parameter #1 \$page of function f expects int<1, 5>, '3' given.", 'same-rule-same-symbol', "'3'"],
        ['argument.type', "Parameter #1 \$status of function f expects int<1, 5>|'HTTP 200 OK', 'HTTP 500 OK' given.", 'same-rule-same-symbol', "'HTTP 500 OK'"],
        ['argument.type', "Parameter #1 \$type of function f expects 'int<1, 5>', 'int<0, 9>' given.", 'same-rule-same-symbol', "'int<0, 9>'"],
        ['argument.type', "Parameter #1 \$sort of function f expects list<'asc'>, list<'desc'> given.", 'generic-template-drift', "list<'desc'>"],
        ['argument.type', "Parameter #1 \$text of function f expects 'it\\'s int<1, 5>', 'it\\'s int<0, 9>' given.", 'same-rule-same-symbol', "'it\\'s int<0, 9>'"],
        ['argument.type', "Parameter #1 \$row of function f expects array{'don\\'t', int<1, 5>, 'x'}, array{'don\\'t', 0, 'x'} given.", 'value-range-mismatch', "array{'don\\'t', 0, 'x'}"],
        // PHPStan escapes string values, but not the keys of a shape.
        ['argument.type', "Parameter #1 \$c of function f expects array{'App\\': string, 'Tests\\': string}, array{'App\\': mixed, 'Tests\\': 'tests/'} given.", 'untyped-mixed-value', "array{'App\\': mixed, 'Tests\\': 'tests/'}"],
        ['argument.type', "Parameter #1 \$c of function f expects array{'App\\': string, 'Tests\\'?: string}, array{'App\\': 'it\\'s', 'Tests\\': null} given.", 'array-shape-drift', "array{'App\\': 'it\\'s', 'Tests\\': null}"],
        ['return.type', "Method P::r() should return array{'App\\': 'src/', n: int<1, 5>} but returns array{'App\\': 'src/', n: 0}.", 'value-range-mismatch', "array{'App\\': 'src/', n: 0}"],
        ['binaryOp.invalid', 'Binary operation "*" between array{\'mixed\\\': \'mixed\'} and 2 results in an error.', 'same-rule-same-symbol', null],
        ['argument.type', "Parameter #1 \$page of function f expects 'Hello, world'|int<1, 5>, 0 given.", 'value-range-mismatch', '0'],
        ['argument.type', "Parameter #1 \$page of function f expects 'it\\'s (a'|int<1, 5>, 0|'it\\'s (a' given.", 'value-range-mismatch', "0|'it\\'s (a'"],
        ['argument.type', "Parameter #1 \$page of function f expects int<1, 5>|'last page', 0|'last page' given.", 'value-range-mismatch', "0|'last page'"],
        ['argument.type', 'Parameter #1 $page of function f expects int<1, 5>, int<0, 9>|null given.', 'nullable-propagation', 'int<0, 9>|null'],
        ['return.type', 'Function f() should return array<int<0, max>, int> but returns array<string, int>.', 'generic-template-drift', 'array<string, int>'],
        ['return.type', 'Function f() should return array{a: int, ...} but returns array{a: string, ...}.', 'array-shape-drift', 'array{a: string, ...}'],
        // The identifier group names a kind that does not fit.
        ['empty.notAllowed', 'Construct empty() is not allowed. Use more strict comparison.', 'same-rule-same-symbol', null],
        ['missingType.checkedException', "Function f() throws checked exception RuntimeException but it's missing from the PHPDoc @throws tag.", 'same-rule-same-symbol', null],
        // The types in the message belong to the ignored error.
        ['ignore.unmatched', 'Ignored error pattern #should return int but returns null# in path /a.php was not matched in reported errors.', 'stale-ignore-noise', null],
        ['ignore.count', 'Ignored error pattern #should return int but returns null# (return.type) in path /a.php is expected to occur 1 time, but occurred 2 times.', 'ignore-count-mismatch', null],
        [null, 'Ignored error pattern #should return int but returns null# is expected to occur 1 time, but occurred 2 times.', 'ignore-count-mismatch', null],
        [null, 'Internal error: boom while analysing file /project/src/Example.php', 'phpstan-internal-error', null],
        [null, 'Child process error (exit code 255): Allowed memory size exhausted', 'phpstan-internal-error', null],
        // The method name says "null", the types do not.
        ['return.type', 'Method App\Assert::allNullOrString() should return int but returns string.', 'same-rule-same-symbol', 'string'],
        ['argument.type', "Parameter #1 \$mode of function fopen expects string, 'a|null'|int given.", 'same-rule-same-symbol', "'a|null'|int"],
    ];

    public static function run(): void
    {
        self::assertKinds();
        self::assertSymbols();
    }

    private static function assertKinds(): void
    {
        foreach (self::CASES as [$identifier, $message, $kind, $inferredType]) {
            $cluster = self::cluster($identifier, $message);
            TestCase::assertSame($kind, $cluster['kind'], 'Wrong category for: ' . $message);
            TestCase::assertSame($inferredType, $cluster['representativeIssues'][0]['symbolContext']['inferredType'], 'Wrong inferred type for: ' . $message);
        }
    }

    private static function assertSymbols(): void
    {
        $cases = [
            // identifier, message, class, method, property, function
            ['class.notFound', 'Property App\Cache::$client has unknown class Predis\Client as its type.', 'Predis\Client', null, 'client', null],
            ['class.notFound', 'Parameter $client of method App\Cache::connect() has invalid type Predis\Client.', 'Predis\Client', 'App\Cache::connect', null, null],
            ['interface.notFound', 'Class App\Cache implements unknown interface App\CacheInterfce.', 'App\CacheInterfce', null, null, null],
            ['return.type', 'Function name() should return int but returns string.', null, null, null, 'name'],
            ['arguments.count', 'Class Name constructor invoked with 1 parameter, 0 required.', 'Name', 'Name::__construct', null, null],
            ['missingType.parameter', 'Anonymous function should have a type.', null, null, null, null],
            ['new.static', 'Unsafe usage of new static().', null, null, null, null],
        ];

        foreach ($cases as [$identifier, $message, $class, $method, $property, $function]) {
            $context = self::cluster($identifier, $message)['representativeIssues'][0]['symbolContext'];
            TestCase::assertSame(
                [$class, $method, $property, $function],
                [$context['className'], $context['methodName'], $context['propertyName'], $context['functionName']],
                'Wrong symbols for: ' . $message,
            );
        }
    }

    /**
     * @return array{kind: string, representativeIssues: non-empty-list<array{symbolContext: array{className: ?string, methodName: ?string, propertyName: ?string, functionName: ?string, inferredType: ?string}}>}
     */
    private static function cluster(?string $identifier, string $message): array
    {
        $json = (new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'json']]))->formatPhpstanJsonExport([
            'totals' => ['errors' => 0, 'file_errors' => 1],
            'files' => ['/project/src/Example.php' => ['errors' => 1, 'messages' => [
                ['message' => $message, 'line' => 3, 'ignorable' => true, ...($identifier !== null ? ['identifier' => $identifier] : [])],
            ]]],
            'errors' => [],
        ]);

        /** @var array{clusters: non-empty-list<array{kind: string, representativeIssues: non-empty-list<array{symbolContext: array{className: ?string, methodName: ?string, propertyName: ?string, functionName: ?string, inferredType: ?string}}>}>} $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $decoded['clusters'][0];
    }
}
