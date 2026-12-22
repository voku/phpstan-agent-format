<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use PHPStan\Command\AnalysisResult;
use stdClass;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Context\ContextExtractor;
use Voku\PhpstanAgentFormat\Context\ContextTraceBuilder;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\CodeSnippet;
use Voku\PhpstanAgentFormat\Dto\FileLocation;
use Voku\PhpstanAgentFormat\Dto\TraceHop;
use Voku\PhpstanAgentFormat\Ingestion\ImportedPhpstanError;
use Voku\PhpstanAgentFormat\Normalizer\IssueNormalizer;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class IssueNormalizerTest
{
    public static function run(): void
    {
        $fixtureFile = dirname(__DIR__) . '/Fixture/Sample.php';
        TestCase::assertTrue(is_file($fixtureFile), 'Fixture file should exist.');

        $error = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return 'Sample.php';
            }

            public function getFilePath(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 9;
            }

            public function getNodeLine(): int
            {
                return 7;
            }

            public function getNodeType(): string
            {
                return 'PhpParser\\Node\\Expr\\FuncCall';
            }

            public function getMessage(): string
            {
                return 'Parameter #1 $string of function strlen expects string, string|null given.';
            }

            public function getIdentifier(): string
            {
                return 'argument.type';
            }

            public function getTip(): string
            {
                return 'Because the type is coming from a PHPDoc, you can turn off this check by setting <fg=cyan>treatPhpDocTypesAsCertain: false</> in your <fg=cyan>%configurationFile%</>.';
            }
        };
        $methodParameterTypeError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 9;
            }

            public function getMessage(): string
            {
                return 'Method Demo::run() expects parameter #1 $value to be string, int given.';
            }

            public function getIdentifier(): string
            {
                return 'argument.type';
            }
        };
        $genericParameterTypeError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 9;
            }

            public function getMessage(): string
            {
                return 'Parameter #1 $items of function genericParameterFixture expects array<int, string>, array<string, int> given.';
            }

            public function getIdentifier(): string
            {
                return 'argument.type';
            }
        };
        $digitGenericParameterTypeError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 9;
            }

            public function getMessage(): string
            {
                return 'Parameter #1 $items of function genericParameterFixture expects Model1<int, string>, Model2<string, int> given.';
            }

            public function getIdentifier(): string
            {
                return 'argument.type';
            }
        };
        $nonObjectMethodError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 8;
            }

            public function getMessage(): string
            {
                return 'Cannot call method trim() on string.';
            }

            public function getIdentifier(): string
            {
                return 'method.nonObject';
            }
        };
        $arrayShapeReturnError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 8;
            }

            public function getMessage(): string
            {
                return "Function arrayShapeFixture() should return array{foo: int} but returns array{foo: 'x'}.";
            }

            public function getIdentifier(): string
            {
                return 'return.type';
            }
        };
        $nonObjectPropertyError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 8;
            }

            public function getMessage(): string
            {
                return 'Cannot access property $length on string.';
            }

            public function getIdentifier(): string
            {
                return 'property.nonObject';
            }
        };
        $undefinedPropertyError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 8;
            }

            public function getMessage(): string
            {
                return 'Access to an undefined property Demo::$missingProperty.';
            }

            public function getIdentifier(): string
            {
                return 'property.notFound';
            }
        };
        $offsetAccessError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 8;
            }

            public function getMessage(): string
            {
                return "Offset 'foo' does not exist on string.";
            }

            public function getIdentifier(): string
            {
                return 'offsetAccess.notFound';
            }
        };
        $returnedValueTipError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 9;
            }

            public function getMessage(): string
            {
                return 'Parameter #1 $string of function strlen expects string, string|null given.';
            }

            public function getIdentifier(): string
            {
                return 'argument.type';
            }

            public function getTip(): string
            {
                return 'If Demo::value() is impure, add <fg=cyan>@phpstan-impure</> PHPDoc tag above its declaration. Learn more: <fg=cyan>https://phpstan.org/blog/remembering-and-forgetting-returned-values</>';
            }
        };
        $nonFileSpecificError = new class () {
            public function getMessage(): string
            {
                return 'Global configuration is invalid.';
            }

            public function getIdentifier(): string
            {
                return 'config.invalid';
            }
        };

        $normalizer = new IssueNormalizer(
            new ContextExtractor(new AgentFormatConfig('agentJson', 30, 3, 1, 1, false, true, 12000, [])),
            new ContextTraceBuilder(),
        );

        $issues = $normalizer->normalize(new AnalysisResult([$error], []));
        $issue = $issues[0];

        TestCase::assertSame($fixtureFile, $issue->location->file, 'File path should prefer PHPStan filePath when available.');
        TestCase::assertSame('string', $issue->symbolContext->expectedType, 'Expected type should be extracted from PHPStan messages.');
        TestCase::assertSame('string', $issue->symbolContext->parameterName, 'Parameter names should be extracted from PHPStan messages.');
        TestCase::assertSame('string|null', $issue->symbolContext->inferredType, 'Given type should be extracted from PHPStan messages.');
        TestCase::assertSame('phpdoc', $issue->symbolContext->typeOrigin, 'PHPDoc type origin should be detected from PHPStan tips.');
        TestCase::assertSame(1, count($issue->secondaryLocations), 'Node origin should be promoted to a secondary location.');
        TestCase::assertSame(7, $issue->secondaryLocations[0]->line, 'Node line should be preserved for deeper tracing.');
        TestCase::assertTrue(count($issue->snippet->lines) > 0, 'Snippet extraction should use the actionable file path.');
        TestCase::assertSame('primary', $issue->contextTrace->hops[0]->kind, 'Context hops should expose stable kinds.');

        $summaries = array_map(static fn ($hop): string => $hop->summary, $issue->contextTrace->hops);
        $hasNodeContext = false;
        $hasPhpDocHint = false;
        foreach ($summaries as $summary) {
            $hasNodeContext = $hasNodeContext || str_contains($summary, 'AST node');
            $hasPhpDocHint = $hasPhpDocHint || str_contains($summary, 'PHPDoc');
        }

        TestCase::assertTrue($hasNodeContext, 'Context trace should include the PHPStan node context.');
        TestCase::assertTrue($hasPhpDocHint, 'Context trace should include the PHPStan type-origin hint.');

        $parameterIssues = $normalizer->normalize(new AnalysisResult([$methodParameterTypeError], []));
        TestCase::assertSame('value', $parameterIssues[0]->symbolContext->parameterName, 'Method parameter names should be exposed for repair suggestions.');
        TestCase::assertSame('string', $parameterIssues[0]->symbolContext->expectedType, 'Method parameter messages should expose the expected type.');
        TestCase::assertSame('int', $parameterIssues[0]->symbolContext->inferredType, 'Parameter-focused PHPStan messages should also expose the given type.');

        $genericParameterIssues = $normalizer->normalize(new AnalysisResult([$genericParameterTypeError], []));
        TestCase::assertSame('items', $genericParameterIssues[0]->symbolContext->parameterName, 'Generic parameter messages should preserve the argument name.');
        TestCase::assertSame('genericParameterFixture', $genericParameterIssues[0]->symbolContext->functionName, 'Generic parameter messages should preserve the function name.');
        TestCase::assertSame('array<int, string>', $genericParameterIssues[0]->symbolContext->expectedType, 'Generic parameter messages should preserve expected types with nested commas.');
        TestCase::assertSame('array<string, int>', $genericParameterIssues[0]->symbolContext->inferredType, 'Generic parameter messages should preserve inferred types with nested commas.');
        TestCase::assertSame(
            'Generic or template arguments drifted from the declared contract.',
            $genericParameterIssues[0]->fixHint->rootCauseSummary,
            'Generic parameter messages should get the dedicated generic mismatch fix hint.'
        );

        $digitGenericParameterIssues = $normalizer->normalize(new AnalysisResult([$digitGenericParameterTypeError], []));
        TestCase::assertSame('Model1<int, string>', $digitGenericParameterIssues[0]->symbolContext->expectedType, 'Generic detection should preserve expected types containing digits.');
        TestCase::assertSame('Model2<string, int>', $digitGenericParameterIssues[0]->symbolContext->inferredType, 'Generic detection should preserve inferred types containing digits.');
        TestCase::assertSame(
            'Generic or template arguments drifted from the declared contract.',
            $digitGenericParameterIssues[0]->fixHint->rootCauseSummary,
            'Generic mismatch fix hints should still apply when type identifiers contain digits.'
        );

        $nonObjectIssues = $normalizer->normalize(new AnalysisResult([$nonObjectMethodError], []));
        TestCase::assertSame('trim', $nonObjectIssues[0]->symbolContext->methodName, 'Non-object method access should expose the accessed member name.');
        TestCase::assertSame('string', $nonObjectIssues[0]->symbolContext->inferredType, 'Non-object method access should expose the receiver type.');

        $arrayShapeIssues = $normalizer->normalize(new AnalysisResult([$arrayShapeReturnError], []));
        TestCase::assertSame('arrayShapeFixture', $arrayShapeIssues[0]->symbolContext->functionName, 'Return-type messages should preserve function names.');
        TestCase::assertSame('array{foo: int}', $arrayShapeIssues[0]->symbolContext->expectedType, 'Return-type messages should expose expected return types.');
        TestCase::assertSame("array{foo: 'x'}", $arrayShapeIssues[0]->symbolContext->inferredType, 'Return-type messages should expose actual return types.');

        $nonObjectPropertyIssues = $normalizer->normalize(new AnalysisResult([$nonObjectPropertyError], []));
        TestCase::assertSame('length', $nonObjectPropertyIssues[0]->symbolContext->propertyName, 'Non-object property access should expose the accessed property name.');
        TestCase::assertSame('string', $nonObjectPropertyIssues[0]->symbolContext->inferredType, 'Non-object property access should expose the receiver type.');

        $undefinedPropertyIssues = $normalizer->normalize(new AnalysisResult([$undefinedPropertyError], []));
        TestCase::assertSame('Demo', $undefinedPropertyIssues[0]->symbolContext->className, 'Undefined property messages should preserve the declaring class.');
        TestCase::assertSame('missingProperty', $undefinedPropertyIssues[0]->symbolContext->propertyName, 'Undefined property messages should expose the missing property name.');

        $offsetAccessIssues = $normalizer->normalize(new AnalysisResult([$offsetAccessError], []));
        TestCase::assertSame('string', $offsetAccessIssues[0]->symbolContext->inferredType, 'Offset-access messages should expose the container type.');
        TestCase::assertSame('The inferred container type does not define the accessed offset.', $offsetAccessIssues[0]->fixHint->rootCauseSummary, 'Offset-access issues should provide a dedicated fix hint.');

        $metadataRichError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 9;
            }

            public function getMessage(): string
            {
                return 'Generic mismatch.';
            }

            public function getIdentifier(): string
            {
                return 'argument.type';
            }

            /**
             * @return array<string, mixed>
             */
            public function getMetadata(): array
            {
                return [
                    'symbol' => [
                        'className' => 'MetadataDemo',
                        'methodName' => 'repair',
                        'parameterName' => '$payload',
                    ],
                    'types' => [
                        'expectedType' => 'array<int, string>',
                        'inferredType' => 'array<string, int>',
                    ],
                    'origin' => [
                        'typeOrigin' => 'metadata',
                    ],
                ];
            }
        };

        $metadataIssues = $normalizer->normalize(new AnalysisResult([$metadataRichError], []));
        TestCase::assertSame('MetadataDemo::repair', $metadataIssues[0]->symbolContext->methodName, 'Metadata-backed method names should be preferred over message heuristics.');
        TestCase::assertSame('payload', $metadataIssues[0]->symbolContext->parameterName, 'Metadata-backed parameter names should be normalized.');
        TestCase::assertSame('array<int, string>', $metadataIssues[0]->symbolContext->expectedType, 'Metadata-backed expected types should be preserved.');
        TestCase::assertSame('array<string, int>', $metadataIssues[0]->symbolContext->inferredType, 'Metadata-backed inferred types should be preserved.');
        TestCase::assertSame('metadata', $metadataIssues[0]->symbolContext->typeOrigin, 'Metadata-backed type origins should be surfaced.');

        $metadataListError = new class ($fixtureFile) {
            public function __construct(private readonly string $file)
            {
            }

            public function getFile(): string
            {
                return $this->file;
            }

            public function getLine(): int
            {
                return 9;
            }

            public function getMessage(): string
            {
                return 'Generic mismatch in list metadata.';
            }

            public function getIdentifier(): string
            {
                return 'argument.type';
            }

            /**
             * @return array<string, mixed>
             */
            public function getMetadata(): array
            {
                return [
                    'candidates' => [
                        [
                            'parameterName' => '$items',
                            'expectedType' => 'array<int, string>',
                        ],
                        [
                            'inferredType' => 'array<string, int>',
                        ],
                    ],
                ];
            }
        };

        $metadataListIssues = $normalizer->normalize(new AnalysisResult([$metadataListError], []));
        TestCase::assertSame('items', $metadataListIssues[0]->symbolContext->parameterName, 'Metadata normalization should preserve nested list entries.');
        TestCase::assertSame('array<int, string>', $metadataListIssues[0]->symbolContext->expectedType, 'List-based metadata should preserve expected types.');
        TestCase::assertSame('array<string, int>', $metadataListIssues[0]->symbolContext->inferredType, 'List-based metadata should preserve inferred types.');

        $returnedValueIssues = $normalizer->normalize(new AnalysisResult([$returnedValueTipError], []));
        TestCase::assertSame('returned-value', $returnedValueIssues[0]->symbolContext->typeOrigin, 'Returned-value hints should be surfaced as a dedicated type origin.');

        $nonFileSpecificIssues = $normalizer->normalize(new AnalysisResult([], ['General PHPStan error.', $nonFileSpecificError]));
        TestCase::assertSame(2, count($nonFileSpecificIssues), 'Non-file-specific errors should still be normalized.');
        TestCase::assertSame('unknown.php', $nonFileSpecificIssues[0]->location->file, 'Non-file-specific errors should use the synthetic location.');
        $nonFileSpecificMessages = array_map(static fn ($issue): string => $issue->message, $nonFileSpecificIssues);
        TestCase::assertTrue(in_array('Global configuration is invalid.', $nonFileSpecificMessages, true), 'Object-shaped non-file-specific errors should preserve their message.');

        self::assertTypesAreExtractedCompletely($normalizer);
        self::assertIgnoreMessagesYieldNoTypesOrSymbols($normalizer);
        self::assertTipsAreComplete($normalizer);
        self::assertNonIgnorableErrorsAreMarked($normalizer);
        self::assertTraitErrorsPointAtTheTrait($normalizer);
        self::assertIncompleteResultsAreDetected($normalizer);
    }

    private static function assertTypesAreExtractedCompletely(IssueNormalizer $normalizer): void
    {
        $inferredTypes = [
            'Method Gap\Shape::unsealed() should return array{a: int, ...} but returns array{a: string, ...}.' => 'array{a: string, ...}',
            'Method Gap\Shape::typed() should return array{a: int, ...<string, int>} but returns array{a: string, ...<string, int>}.' => 'array{a: string, ...<string, int>}',
            'Method Gap\Shape::fl() should return float<0.0, 1.0> but returns float<0.0, 1.5>.' => 'float<0.0, 1.5>',
            'Method Gap\Shape::lit() should return 1.5|2.5 but returns 1.5|3.5.' => '1.5|3.5',
            "Method Gap\Shape::s() should return 'a.b'|'c.d' but returns 'x.y'." => "'x.y'",
            'Method Gap\Shape::f() should return int but returns string because the finally block modifies the value returned by reference.' => 'string',
            'Cannot call method foo() on array{a: int, ...}.' => 'array{a: int, ...}',
            "Cannot access property \$foo on 'x.y'." => "'x.y'",
            'Offset 0 might not exist on list<int>.' => 'list<int>',
            "Offset 'b' does not exist on array{a: 1.5}." => 'array{a: 1.5}',
            'Property Gap\Shape::$p (array{a: int, ...}) does not accept array{a: string, ...}.' => 'array{a: string, ...}',
            'Property Gap\Shape::$p (int) does not accept default value of type 1.5.' => '1.5',
            'Constant Gap\Shape::C (int) does not accept value 1.5.' => '1.5',
        ];

        foreach ($inferredTypes as $message => $inferredType) {
            $issues = $normalizer->normalizeRaw([new ImportedPhpstanError($message, '/app/src/Foo.php', 1, 'return.type', null)], []);
            TestCase::assertSame($inferredType, $issues[0]->symbolContext->inferredType, 'A dot inside a type must not end the type: ' . $message);
        }
    }

    private static function assertIgnoreMessagesYieldNoTypesOrSymbols(IssueNormalizer $normalizer): void
    {
        $message = 'Ignored error pattern #^Method Foo\:\:bar\(\) should return int but returns string\.$# in path /app/src/Ig2.php is expected to occur 1 time, but occurred 2 times.';
        $issues = $normalizer->normalizeRaw([new ImportedPhpstanError($message, '/app/src/Ig2.php', 5, 'ignore.count', null)], [$message]);

        foreach ($issues as $issue) {
            TestCase::assertSame(null, $issue->symbolContext->expectedType, 'The quoted pattern of an ignore must not yield an expected type.');
            TestCase::assertSame(null, $issue->symbolContext->inferredType, 'The quoted pattern of an ignore must not yield an inferred type.');
            TestCase::assertSame(null, $issue->symbolContext->className ?? $issue->symbolContext->methodName, 'The quoted pattern of an ignore must not yield a symbol.');
        }
    }

    private static function assertTipsAreComplete(IssueNormalizer $normalizer): void
    {
        $longLine = str_repeat('x', 480);
        $phpDocTip = 'Because the type is coming from a PHPDoc, you can turn off this check by setting <fg=cyan>treatPhpDocTypesAsCertain: false</> in your <fg=cyan>%configurationFile%</>.';
        $summaries = [
            // from OverridingPropertyRule
            "You can fix 3rd party PHPDoc types with stub files:\n   <fg=cyan>https://phpstan.org/user-guide/stub-files</>\n   This error can be turned off by setting\n   <fg=cyan>reportMaybesInPropertyPhpDocTypes: false</> in your <fg=cyan>%configurationFile%</>."
                => 'PHPStan tip: You can fix 3rd party PHPDoc types with stub files: https://phpstan.org/user-guide/stub-files This error can be turned off by setting reportMaybesInPropertyPhpDocTypes: false in your custom.neon.',
            // RuleErrorBuilder::addTip() makes a list of several tips
            "• Offset 'a' (array<int, string>) does not accept type array<string, int>.\n• “b” is not a list." => "PHPStan tip: Offset 'a' (array<int, string>) does not accept type array<string, int>. “b” is not a list.",
            "• $phpDocTip\n• Use -> instead." => 'PHPStan reports that the current type certainty comes from PHPDoc. PHPStan tip: Use -> instead.',
            $phpDocTip => 'PHPStan reports that the current type certainty comes from PHPDoc.',
            "$longLine\nThis line is too much.\nThis one, too." => "PHPStan tip: $longLine [...].",
            'Learn more at https://phpstan.org/user-guide/discovering-symbols' => null,
        ];

        foreach ($summaries as $tip => $summary) {
            $error = new ImportedPhpstanError('Message.', '/app/src/Foo.php', 1, 'property.phpDocType', $tip);
            $issue = $normalizer->normalizeRaw([$error], [], 'custom.neon')[0];
            $hops = array_values(array_filter($issue->contextTrace->hops, static fn (TraceHop $hop): bool => $hop->kind === 'phpstan-tip'));
            TestCase::assertSame($summary, $hops[0]->summary ?? null, 'All lines of a tip belong to the report: ' . $tip);
        }

        $error = new ImportedPhpstanError('Message.', '/app/src/Foo.php', 1, 'x.y', 'Change %configurationFile%.');
        foreach (['/app/config/custom.neon' => 'PHPStan tip: Change custom.neon.', '' => 'PHPStan tip: Change phpstan.neon.'] as $configFile => $summary) {
            $issue = $normalizer->normalize(new AnalysisResult([$error], [], $configFile !== '' ? $configFile : null))[0];
            TestCase::assertSame(['phpstan-tip'], self::hopKinds($issue, $summary), 'A tip names the config file of the project.');
        }
    }

    private static function assertNonIgnorableErrorsAreMarked(IssueNormalizer $normalizer): void
    {
        $issue = $normalizer->normalizeRaw([new ImportedPhpstanError('Message.', '/app/src/Foo.php', 1, 'return.missing', null, ignorable: false)])[0];
        foreach ([$issue, $issue->withSecondaryLocations([]), $issue->withoutExtractedContext(), $issue->withSnippet(new CodeSnippet(1, 1, []))] as $copy) {
            TestCase::assertSame(false, $copy->toArray()['ignorable'] ?? null, 'An error that cannot be ignored must say so.');
        }

        foreach ([new ImportedPhpstanError('Message.', '/app/src/Foo.php', 1, 'return.type', null), new stdClass()] as $error) {
            TestCase::assertTrue(!array_key_exists('ignorable', $normalizer->normalizeRaw([$error])[0]->toArray()), 'Ignorable errors and unknown ignorability are not marked.');
        }
    }

    private static function assertTraitErrorsPointAtTheTrait(IssueNormalizer $normalizer): void
    {
        $traitFile = dirname(__DIR__) . '/Fixture/TraitError.php';
        $error = new ImportedPhpstanError(
            message: 'Method Foo::brokenReturn() should return int but returns string.',
            file: $traitFile . ' (in context of class Foo)',
            line: 14,
            identifier: 'return.type',
            tip: null,
            nodeLine: 12,
            nodeType: 'Stmt',
            traitFilePath: $traitFile,
        );

        $issue = $normalizer->normalizeRaw([$error], [])[0];
        TestCase::assertSame([$traitFile, 14], [$issue->location->file, $issue->location->line], 'The line of a trait error belongs to the trait file.');
        TestCase::assertSame([$traitFile], array_map(static fn (FileLocation $location): string => $location->file, $issue->secondaryLocations), 'The node line belongs to the trait file, too.');
        TestCase::assertSame(['trait-context'], self::hopKinds($issue, 'Reported while analysing class Foo.'), 'Without a path the hop names the using class only.');
        TestCase::assertSame('Foo', $issue->traitUser, 'Clustering needs the using class.');

        $withoutContext = new ImportedPhpstanError('Trait error.', $traitFile, 14, null, null, traitFilePath: $traitFile);
        TestCase::assertTrue(
            !in_array('trait-context', array_map(static fn (TraceHop $hop): string => $hop->kind, $normalizer->normalizeRaw([$withoutContext], [])[0]->contextTrace->hops), true),
            'An error that PHPStan reports for the trait itself has no using class.',
        );
    }

    private static function assertIncompleteResultsAreDetected(IssueNormalizer $normalizer): void
    {
        $ordinary = new ImportedPhpstanError('Undefined variable: $foo', '/app/src/Foo.php', 1, 'variable.undefined', null);
        $exception = new ImportedPhpstanError('Syntax error', '/app/src/Foo.php', 1, 'phpstan.parse', null, nonIgnorableException: true);

        TestCase::assertTrue(!$normalizer->isIncomplete([$ordinary], ['Global configuration is invalid.']), 'Ordinary errors do not make a result incomplete.');
        TestCase::assertTrue(!$normalizer->isIncomplete([new stdClass()], []), 'Errors without exception information do not make a result incomplete.');
        TestCase::assertTrue($normalizer->isIncomplete([$ordinary, $exception], []), 'An error with a non-ignorable exception hides other errors.');
        TestCase::assertTrue($normalizer->isIncomplete([], ['Internal error: boom while analysing file /app/src/Foo.php']), 'A crash hides other errors.');
        TestCase::assertTrue($normalizer->isIncomplete([], ['Child process was killed by signal SIGKILL.']), 'A lost worker hides other errors.');

        $invalidIgnore = 'Ignored error {"path":"/app/src/Foo.php"} is missing a message or an identifier.';
        TestCase::assertTrue($normalizer->isIncomplete([], [$invalidIgnore]), 'PHPStan does not analyse anything if an ignoreErrors entry is invalid.');
        TestCase::assertTrue(!$normalizer->isIncomplete([], [sprintf('Ignored error "%s" was not matched in reported errors.', $invalidIgnore)]), 'An unmatched ignore does not make a result incomplete.');
    }

    /**
     * @return list<string> kinds of the hops with that summary
     */
    private static function hopKinds(AgentIssue $issue, string $summary): array
    {
        return array_values(array_map(
            static fn (TraceHop $hop): string => $hop->kind,
            array_filter($issue->contextTrace->hops, static fn (TraceHop $hop): bool => $hop->summary === $summary),
        ));
    }
}
