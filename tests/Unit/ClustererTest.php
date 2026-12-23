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
use Voku\PhpstanAgentFormat\Dto\ListedIssue;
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

        self::assertDistinctMessagesAreNeverSuppressed();
        self::assertSameProblemInSeveralFilesIsOneCluster();
        self::assertConsequencesJoinTheirCause();
        self::assertIdsSurviveMovedLines();
        self::assertBlockingClustersComeFirst();
        self::assertSystematicIssuesAreOneCluster();
    }

    private static function assertDistinctMessagesAreNeverSuppressed(): void
    {
        $issues = [];
        for ($i = 0; $i < 30; ++$i) {
            $issues[] = self::issue('p' . $i, 10 + $i, sprintf('Property Foo::$p%d has no type specified.', $i), 'missingType.property');
        }

        [$cluster] = self::clusterer()->cluster($issues);

        TestCase::assertSame(0, $cluster->suppressedDuplicateCount, 'Different messages are not duplicates of each other.');
        TestCase::assertSame([1, 20, 9], [count($cluster->representativeIssues), count($cluster->additionalIssues), $cluster->additionalIssuesOmitted], 'Messages without context should be listed, and counted beyond the limit.');
        TestCase::assertSame(30, $cluster->issueCount(), 'Every issue should be accounted for.');
        TestCase::assertSame(30, count($cluster->affectedFiles), 'Every location should stay in affectedFiles.');
    }

    private static function assertSameProblemInSeveralFilesIsOneCluster(): void
    {
        $message = 'Parameter #1 $user of method Foo::send() expects User, User|null given.';
        $clusters = self::clusterer()->cluster([
            self::issue('a', 5, $message, 'argument.type', null, '/tmp/a.php', 'User|null'),
            self::issue('b', 9, $message, 'argument.type', null, '/tmp/b.php', 'User|null'),
        ]);

        TestCase::assertSame(1, count($clusters), 'One message about one symbol should be one cluster, also across files.');
        TestCase::assertSame(['/tmp/a.php:5', '/tmp/b.php:9'], $clusters[0]->affectedFiles, 'All call sites should be listed.');
        TestCase::assertSame(
            [['/tmp/a.php', 'argument.type', $message, [5]], ['/tmp/b.php', 'argument.type', $message, [9]]],
            array_map(static fn (ListedIssue $issue): array => [$issue->file, $issue->ruleIdentifier, $issue->message, $issue->lines], $clusters[0]->listedIssues),
            'Every message should be known per file, with its lines.',
        );
    }

    private static function assertConsequencesJoinTheirCause(): void
    {
        $clusters = self::clusterer()->cluster([
            self::issue('a', 5, 'Binary operation "+" between mixed and 1 results in an error.', 'binaryOp.invalid', null, '/tmp/a.php', 'mixed'),
            self::issue('b', 5, 'Call to an undefined method Foo::bar().', 'method.notFound'),
            self::issue('c', 50, 'Cannot cast mixed to int.', 'cast.int', null, '/tmp/a.php', 'mixed'),
        ]);

        TestCase::assertSame(2, count($clusters), 'A mixed error on the line of an undefined method is a consequence, other lines are not.');
        TestCase::assertSame(['undefined-member-from-inferred-type', 'method.notFound', 2], [$clusters[0]->kind, $clusters[0]->ruleIdentifier, $clusters[0]->issueCount()], 'The cause should name the cluster.');
        TestCase::assertSame('untyped-mixed-value', $clusters[1]->kind, 'Unrelated mixed errors should keep their own cluster.');
    }

    private static function assertIdsSurviveMovedLines(): void
    {
        $before = self::clusterer()->cluster([self::issue('a', 12), self::issue('b', 13)]);
        $after = self::clusterer()->cluster([self::issue('a', 112), self::issue('b', 113)]);

        TestCase::assertSame($before[0]->clusterId, $after[0]->clusterId, 'Cluster ids should not change because other code moved the lines.');
    }

    private static function assertBlockingClustersComeFirst(): void
    {
        $clusters = self::clusterer()->cluster([
            self::issue('a', 1),
            self::issue('b', 2),
            self::issue('c', 90, "Syntax error, unexpected ';' on line 90", 'phpstan.parse', null, '/tmp/z.php'),
        ]);

        TestCase::assertSame('syntax-error', $clusters[0]->kind, 'A file that cannot be parsed hides other findings, so it comes first.');
    }

    private static function assertSystematicIssuesAreOneCluster(): void
    {
        $issues = [];
        for ($i = 0; $i < 6; ++$i) {
            $issues[] = self::issue('r' . $i, 10 * $i + 1, sprintf('Method Foo::m%d() should return int but returns string.', $i), 'return.type', null, '/tmp/a.php', 'string' . $i);
        }

        TestCase::assertSame(1, count(self::clusterer()->cluster($issues)), 'The same rule all over one file should be one cluster.');
        TestCase::assertSame(4, count(self::clusterer()->cluster(array_slice($issues, 0, 4))), 'A few separate problems should stay separate.');
    }

    private static function clusterer(): IssueClusterer
    {
        return new IssueClusterer(AgentFormatConfig::fromParameters(['maxIssuesPerCluster' => 1]));
    }

    private static function issue(
        string $id,
        int $line,
        string $message = 'Call to an undefined method Foo::bar()',
        ?string $ruleIdentifier = 'method.undefined',
        ?string $typeOrigin = 'method.undefined',
        string $file = '/tmp/a.php',
        string $inferredType = 'Foo',
    ): AgentIssue
    {
        return new AgentIssue(
            id: $id,
            message: $message,
            ruleIdentifier: $ruleIdentifier,
            location: new FileLocation($file, $line),
            symbolContext: new SymbolContext('Foo', 'Foo::bar', null, null, null, null, $inferredType, $typeOrigin),
            snippet: new CodeSnippet($line, $line, ['foo();']),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('wrong inferred type', 'add guard or fix upstream type'),
        );
    }
}
