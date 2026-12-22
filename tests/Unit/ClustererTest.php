<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use Voku\PhpstanAgentFormat\Cluster\IssueClusterer;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\CodeSnippet;
use Voku\PhpstanAgentFormat\Dto\ContextTrace;
use Voku\PhpstanAgentFormat\Dto\FileLocation;
use Voku\PhpstanAgentFormat\Dto\FixHint;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class ClustererTest
{
    public static function run(): void
    {
        $config = AgentFormatConfig::fromParameters(['maxClusters' => 30, 'maxIssuesPerCluster' => 1]);
        $clusterer = new IssueClusterer($config);

        $issueA = self::issue('a', 12);
        $issueB = self::issue('b', 13);

        $clusters = $clusterer->cluster([$issueA, $issueB]);
        TestCase::assertSame(1, count($clusters), 'Related issues should cluster together.');
        TestCase::assertSame(1, count($clusters[0]->representativeIssues), 'Representative issue limit should apply.');
        TestCase::assertSame(1, $clusters[0]->suppressedDuplicateCount, 'Duplicates should be counted as suppressed.');
        TestCase::assertSame(['/tmp/a.php:12', '/tmp/a.php:13'], $clusters[0]->affectedFiles, 'Affected files should include line-number references.');

        $missingPropertyType = self::issue('c', 20, 'Property Foo::$bar has no type specified.', 'missingType.property', 'missingType.property');
        $missingMethodType = self::issue('d', 21, 'Method Foo::run() has parameter $value with no type specified.', 'missingType.parameter', 'missingType.parameter');

        $identifierClusters = $clusterer->cluster([$missingPropertyType, $missingMethodType]);
        TestCase::assertSame(1, count($identifierClusters), 'Issues in the same PHPStan identifier family should cluster together.');
        TestCase::assertSame('missing-type-declaration', $identifierClusters[0]->kind, 'Identifier families should drive stable cluster kinds.');

        $nonObjectMethod = self::issue('e', 22, 'Cannot call method trim() on string.', 'method.nonObject', 'method.nonObject');
        $nonObjectClusters = $clusterer->cluster([$nonObjectMethod]);
        TestCase::assertSame('undefined-member-from-inferred-type', $nonObjectClusters[0]->kind, 'Non-object member access should reuse the inferred-member cluster kind.');

        $offsetAccess = self::issue('f', 24, "Offset 'foo' does not exist on string.", 'offsetAccess.notFound', 'offsetAccess.notFound');
        $offsetClusters = $clusterer->cluster([$offsetAccess]);
        TestCase::assertSame('invalid-offset-access', $offsetClusters[0]->kind, 'Offset-access errors should get a dedicated cluster kind.');

        $genericMismatch = new AgentIssue(
            id: 'g',
            message: 'Function genericReturnFixture() should return array<int, string> but returns array<string, int>.',
            ruleIdentifier: 'return.type',
            location: new FileLocation('/tmp/a.php', 30),
            symbolContext: new SymbolContext(null, null, null, 'genericReturnFixture', null, 'array<int, string>', 'array<string, int>', 'return.type'),
            snippet: new CodeSnippet(30, 30, ['return [\'x\' => 1];']),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('generic drift', 'align templates'),
        );
        $genericClusters = $clusterer->cluster([$genericMismatch]);
        TestCase::assertSame('generic-template-drift', $genericClusters[0]->kind, 'Generic argument drift should get a dedicated cluster kind.');

        $digitGenericMismatch = new AgentIssue(
            id: 'h',
            message: 'Function genericReturnFixture() should return Model1<int, string> but returns Model2<string, int>.',
            ruleIdentifier: 'return.type',
            location: new FileLocation('/tmp/a.php', 31),
            symbolContext: new SymbolContext(null, null, null, 'genericReturnFixture', null, 'Model1<int, string>', 'Model2<string, int>', 'return.type'),
            snippet: new CodeSnippet(31, 31, ['return [\'x\' => 1];']),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('generic drift', 'align templates'),
        );
        $digitGenericClusters = $clusterer->cluster([$digitGenericMismatch]);
        TestCase::assertSame('generic-template-drift', $digitGenericClusters[0]->kind, 'Generic drift detection should allow digits in type identifiers.');

        $unmatchedIgnore = self::issue('i', 40, 'Ignored error pattern #foo# in path /tmp/a.php was not matched in reported errors.', 'ignore.unmatched', 'ignore.unmatched');
        $ignoreCount = self::issue('j', 41, 'Ignored error pattern #bar# in path /tmp/a.php is expected to occur 1 time, but occurred 2 times.', 'ignore.count', 'ignore.count');
        TestCase::assertSame(2, count($clusterer->cluster([$unmatchedIgnore, $ignoreCount])), 'Ignore problems with different repair strategies must not share a cluster.');

        $limitedClusterer = new IssueClusterer(AgentFormatConfig::fromParameters(['maxClusters' => 2]));
        TestCase::assertSame(2, count($limitedClusterer->cluster([$issueA, $nonObjectMethod, $offsetAccess])), 'cluster() applies maxClusters.');

        self::assertTraitErrorsShareAClusterAcrossUsingClasses($clusterer);
    }

    private static function assertTraitErrorsShareAClusterAcrossUsingClasses(IssueClusterer $clusterer): void
    {
        $return = 'Method %s::broken() should return int but returns string.';
        $issues = [];
        foreach (['A', 'B', 'C'] as $class) {
            $issues[] = self::traitIssue($class, $class . '1', 14, sprintf($return, $class), 'return.type', new SymbolContext($class, $class . '::broken', null, null, null, 'int', 'string', 'return.type'));
        }

        $clusters = $clusterer->cluster($issues);
        TestCase::assertSame(1, count($clusters), 'One error in a trait is one cluster, however many classes use the trait.');
        TestCase::assertSame(3, count($clusters[0]->representativeIssues) + $clusters[0]->suppressedDuplicateCount, 'The error of each using class is counted.');
        TestCase::assertSame(['/tmp/T.php:14'], $clusters[0]->affectedFiles, 'The trait is the only place to repair.');

        $sameLine = self::traitIssue('A', 'A2', 14, 'Call to an undefined method A::foo().', 'method.notFound', new SymbolContext('A', 'A::foo', null, null, null, null, null, 'method.notFound'));
        $sameLineOtherMethod = self::traitIssue('A', 'A3', 14, 'Call to an undefined method A::bar().', 'method.notFound', new SymbolContext('A', 'A::bar', null, null, null, null, null, 'method.notFound'));
        $nextLine = self::traitIssue('A', 'A4', 15, sprintf($return, 'A'), 'return.type', new SymbolContext('A', 'A::broken', null, null, null, 'int', 'string', 'return.type'));
        TestCase::assertSame(4, count($clusterer->cluster([...$issues, $sameLine, $sameLineOtherMethod, $nextLine])), 'Other members and other lines of the trait keep their own clusters.');

        $missingClasses = $undefinedMethods = $constructorCalls = $functionCalls = [];
        foreach (['A', 'B'] as $class) {
            foreach (['strlen', 'ord'] as $function) {
                $functionCalls[] = self::traitIssue($class, $class . $function, 19, sprintf('Parameter #1 of function %s expects string, int given.', $function), 'argument.type', new SymbolContext(null, null, null, null, null, 'string', 'int', 'argument.type'));
            }
            foreach (['AX', 'AY'] as $other) {
                $missingClasses[] = self::traitIssue($class, $class . $other, 16, sprintf('Instantiated class %s not found.', $other), 'class.notFound', new SymbolContext($other, null, null, null, null, null, null, 'class.notFound'));
                $undefinedMethods[] = self::traitIssue($class, $class . $other, 17, sprintf('Call to an undefined method %s::foo().', $other), 'method.notFound', new SymbolContext($other, $other . '::foo', null, null, null, null, null, 'method.notFound'));
            }
            $constructorCalls[] = self::traitIssue($class, $class, 18, sprintf('Parameter #1 $x of class %s constructor expects int, string given.', $class), 'argument.type', new SymbolContext($class, null, null, null, 'x', 'int', 'string', 'argument.type'));
        }
        TestCase::assertSame([['AX', 'AX'], ['AY', 'AY']], self::classesPerCluster($missingClasses), 'Two missing classes on one line of a trait are two errors.');
        TestCase::assertSame([['AX', 'AX'], ['AY', 'AY']], self::classesPerCluster($undefinedMethods), 'Methods with the same name in two classes are two errors.');
        TestCase::assertSame([['A', 'B']], self::classesPerCluster($constructorCalls), 'Another using class is not another error.');
        TestCase::assertSame(2, count($clusterer->cluster($functionCalls)), 'Errors on one line that differ only in the function are two errors.');
    }

    /**
     * @param list<AgentIssue> $issues
     * @return list<list<?string>>
     */
    private static function classesPerCluster(array $issues): array
    {
        $clusterer = new IssueClusterer(AgentFormatConfig::fromParameters(['maxIssuesPerCluster' => 10]));
        $classes = [];
        foreach ($clusterer->cluster($issues) as $cluster) {
            $classes[] = array_map(static fn (AgentIssue $issue): ?string => $issue->symbolContext->className, $cluster->representativeIssues);
        }
        sort($classes);

        return $classes;
    }

    private static function traitIssue(string $traitUser, string $id, int $line, string $message, string $ruleIdentifier, SymbolContext $symbolContext): AgentIssue
    {
        return new AgentIssue(
            id: $id,
            message: $message,
            ruleIdentifier: $ruleIdentifier,
            location: new FileLocation('/tmp/T.php', $line),
            symbolContext: $symbolContext,
            snippet: new CodeSnippet($line, $line, ['foo();']),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('cause', 'repair'),
            traitUser: $traitUser,
        );
    }

    private static function issue(
        string $id,
        int $line,
        string $message = 'Call to an undefined method Foo::bar()',
        ?string $ruleIdentifier = 'method.undefined',
        ?string $typeOrigin = 'method.undefined',
    ): AgentIssue
    {
        return new AgentIssue(
            id: $id,
            message: $message,
            ruleIdentifier: $ruleIdentifier,
            location: new FileLocation('/tmp/a.php', $line),
            symbolContext: new SymbolContext('Foo', 'Foo::bar', null, null, null, null, 'Foo', $typeOrigin),
            snippet: new CodeSnippet($line, $line, ['foo();']),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('wrong inferred type', 'add guard or fix upstream type'),
        );
    }
}
