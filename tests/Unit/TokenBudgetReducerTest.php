<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use Voku\PhpstanAgentFormat\Budget\TokenBudgetReducer;
use Voku\PhpstanAgentFormat\Classification\IssueKind;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\CodeSnippet;
use Voku\PhpstanAgentFormat\Dto\ContextTrace;
use Voku\PhpstanAgentFormat\Dto\FileLocation;
use Voku\PhpstanAgentFormat\Dto\FixHint;
use Voku\PhpstanAgentFormat\Dto\IssueCluster;
use Voku\PhpstanAgentFormat\Dto\ListedIssue;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Dto\RelatedDefinition;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;
use Voku\PhpstanAgentFormat\Dto\TokenStats;
use Voku\PhpstanAgentFormat\Serializer\SerializerFactory;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class TokenBudgetReducerTest
{
    public static function run(): void
    {
        self::assertLargeBudgetKeepsFullContext();
        self::assertReducerRemovesSecondaryLocationsBeforeOtherContext();
        self::assertReducerShrinksSnippetsBeforeDroppingRepresentatives();
        self::assertReducerDropsExtraRepresentativeIssuesWhenNeeded();
        self::assertBudgetIsALimitAndNothingGetsLost();
        self::assertOmittedIssuesAreListedByRuleAndLine();
        self::assertEveryIssueIsListedByFileWhenClustersCannotShowAll();
        self::assertListKeepsBlockingIssuesAndCountsTheRest();
        self::assertLongReportsBecomeListsWithDeclarations();
    }

    private static function assertBudgetIsALimitAndNothingGetsLost(): void
    {
        $clusters = [];
        for ($i = 0; $i < 60; ++$i) {
            $file = sprintf('/tmp/File%02d.php', $i);
            $clusters[] = new IssueCluster('c' . $i, 'nullable-propagation', 'argument.type', 'root', 'fix', 0.9, [$file . ':20'], [
                self::createIssue(id: 'i' . $i, snippetLines: array_fill(0, 6, str_repeat('$code = 1; ', 8)), secondaryLocationLines: [1, 2], file: $file),
            ], 0, listedIssues: [self::listedIssue($file, 'argument.type', 'Nullable string given to ' . str_repeat('x', 90) . '.', [20])]);
        }

        foreach (['toon', 'json', 'ndjson', 'markdown', 'compact'] as $mode) {
            $config = AgentFormatConfig::fromParameters(['tokenBudget' => 1500, 'outputMode' => $mode]);
            $reduced = (new TokenBudgetReducer($config))->reduce(new PresentationResult('tool', '2.1.x', 60, 0, $clusters, new TokenStats(0, 1500, false)));

            TestCase::assertTrue($reduced->tokenStats->wasReduced, $mode . ' should report the reduction.');
            TestCase::assertTrue($reduced->tokenStats->estimatedTokens <= 1500, $mode . ' should stay within the budget.');
            $isForPrograms = in_array($mode, ['json', 'ndjson'], true);
            $shown = count($isForPrograms ? $reduced->clusters : $reduced->listedIssues);
            TestCase::assertTrue($shown > 0, $mode . ' should always report something to fix.');
            TestCase::assertSame('/tmp/File00.php', $isForPrograms ? $reduced->clusters[0]->representativeIssues[0]->location->file : $reduced->listedIssues[0]->file, $mode . ' should keep the most important issue.');
            TestCase::assertSame(60, $shown + $reduced->omittedIssues(), $mode . ' should account for every issue.');

            $output = SerializerFactory::forMode($config->outputMode)->serialize($reduced);
            TestCase::assertTrue(str_contains($output, sprintf('Incomplete report: %d issues', $reduced->omittedIssues())), $mode . ' should tell the agent that issues are missing.');
            TestCase::assertTrue(str_contains($output, sprintf('/tmp/File%02d.php', $shown)), $mode . ' should tell the agent where the missing issues are.');
        }
    }

    private static function assertOmittedIssuesAreListedByRuleAndLine(): void
    {
        $presentation = static fn (IssueCluster ...$clusters): PresentationResult => new PresentationResult('tool', '2.1.x', 100, 0, [], new TokenStats(0, 1500, false), omittedClusters: array_values($clusters));

        $two = $presentation(
            self::omittedCluster('c1', 3, ['return.type' => [9, 7], '' => [3]]),
            self::omittedCluster('c2', 14, ['argument.type' => [40, 12, 12], 'return.type' => [8], 'new.static' => range(21, 30)]),
        );
        TestCase::assertSame([['file' => '/tmp/a.php', 'issues' => 17]], $two->toArray()['omittedFiles'] ?? null, 'Programs should get the number of issues per file.');

        $list = 'new.static(10):21,22,23,24,25,26,27,28 argument.type(3):12,40 return.type:7,8,9 n/a:3';
        foreach (['agentToon' => '/tmp/a.php,17,"' . $list . '"', 'agentMarkdown' => '- `/tmp/a.php`: 17 issues `' . $list . '`', 'agentCompact' => "omitted:\n  /tmp/a.php(17) " . $list . "\n"] as $mode => $expected) {
            TestCase::assertTrue(str_contains(SerializerFactory::forMode($mode)->serialize($two), $expected), $mode . ' should list the omitted issues by rule and line.');
        }

        $rules = [];
        for ($i = 0; $i < 11; ++$i) {
            $rules['rule.r' . chr(97 + $i)] = [$i + 1];
        }
        $compact = SerializerFactory::forMode('agentCompact')->serialize($presentation(self::omittedCluster('c1', 11, $rules)));
        TestCase::assertTrue(str_contains($compact, "rule.rh:8 +3 more\n") && !str_contains($compact, 'rule.ri'), 'Rules beyond the limit should be counted, not dropped silently.');
        TestCase::assertTrue(!str_contains($compact, 'single file'), 'The report should not send an agent through the project file by file.');
    }

    /**
     * @param array<string, non-empty-list<int>> $linesPerRule
     */
    private static function omittedCluster(string $id, int $issues, array $linesPerRule): IssueCluster
    {
        $issue = self::createIssue(id: 'i1', snippetLines: ['a'], secondaryLocationLines: []);

        $listed = [];
        foreach ($linesPerRule as $rule => $lines) {
            $listed[] = self::listedIssue('/tmp/a.php', $rule !== '' ? $rule : null, 'Broken.', $lines);
        }

        return new IssueCluster($id, 'same-rule-same-symbol', null, 'root', 'fix', 0.6, [], array_fill(0, $issues, $issue), 0, listedIssues: $listed);
    }

    /**
     * @param non-empty-list<int> $lines
     */
    private static function listedIssue(?string $file, ?string $rule, string $message, array $lines, string $kind = IssueKind::UNTYPED_MIXED, ?string $tip = null, bool $fixable = false): ListedIssue
    {
        return new ListedIssue($file, $rule, $message, $lines, $kind, new FixHint('root of ' . $kind, 'fix for ' . $kind), $tip, $fixable);
    }

    /**
     * @param list<ListedIssue> $listed
     */
    private static function cluster(array $listed): IssueCluster
    {
        $issues = array_fill(0, array_sum(array_map(static fn (ListedIssue $issue): int => count($issue->lines), $listed)), self::createIssue(id: 'i', snippetLines: ['a'], secondaryLocationLines: []));

        return new IssueCluster('c', $listed[0]->kind, $listed[0]->ruleIdentifier, 'root', 'fix', 0.6, [], $issues, 0, listedIssues: $listed);
    }

    private static function assertEveryIssueIsListedByFileWhenClustersCannotShowAll(): void
    {
        $shown = self::cluster([
            self::listedIssue('/tmp/b.php', 'argument.type', 'Parameter #1 $a of method App\\B::x() expects int, mixed given.', [30, 12, 30], tip: 'Read this.'),
        ]);
        $overLimit = self::cluster([
            self::listedIssue('/tmp/a.php', 'missingType.return', 'Method App\\Shop\\A::y() has no return type specified.', [7], IssueKind::MISSING_TYPE, 'Read this.', true),
            self::listedIssue('/tmp/b.php', null, 'Something else.', [3], IssueKind::OTHER),
        ]);
        $presentation = new PresentationResult('tool', '2.1.x', 5, 0, [$shown], new TokenStats(0, 1500, false), omittedClusters: [$overLimit]);

        foreach ([
            'toon' => <<<'TOON'
                files:
                  "/tmp/b.php"[2]{lines,rule,message}:
                    3,"",Something else.
                    "12,30",argument.type,"Parameter #1 $a of method App\\B::x() expects int, mixed given. Tip: Read this."
                  "/tmp/a.php"[1]{lines,rule,message}:
                    7,missingType.return,"Method A::y() has no return type specified. [fixable]"
                TOON,
            'markdown' => <<<'MD'
                ## `/tmp/b.php`
                - 3 Something else.
                - 12,30 `argument.type` Parameter #1 $a of method App\B::x() expects int, mixed given. Tip: Read this.

                ## `/tmp/a.php`
                - 7 `missingType.return` Method A::y() has no return type specified. [fixable]
                MD,
            'compact' => <<<'TEXT'
                fix argument.type: fix for untyped-mixed-value
                fix missingType.return: fix for missing-type-declaration
                /tmp/b.php:
                  3 n/a Something else.
                  12,30 argument.type Parameter #1 $a of method App\B::x() expects int, mixed given. Tip: Read this.
                /tmp/a.php:
                  7 missingType.return Method A::y() has no return type specified. [fixable]
                TEXT,
        ] as $mode => $expected) {
            $output = self::render($presentation, $mode, 12000);
            TestCase::assertTrue(str_contains($output, $expected), $mode . " should list every message once, by file and line:\n" . $output);
            TestCase::assertTrue(str_contains($output, 'Every issue is listed'), $mode . ' should say that single files show nothing more.');
            TestCase::assertTrue(!str_contains($output, 'clusters') && !str_contains($output, 'omitted') && !str_contains($output, 'nextStep'), $mode . ' should not call a complete list incomplete.');
        }

        foreach (['json', 'ndjson'] as $mode) {
            $output = self::render($presentation, $mode, 12000);
            TestCase::assertTrue(str_contains($output, 'representativeIssues') && str_contains($output, 'omittedClusters') && !str_contains($output, '"files"'), $mode . ' should keep its schema for programs.');
        }

        $complete = new PresentationResult('tool', '2.1.x', 3, 0, [$shown], new TokenStats(0, 1500, false));
        TestCase::assertTrue(str_contains(self::render($complete, 'toon', 12000), 'representativeIssues'), 'Clusters should stay when they show every message.');
        TestCase::assertTrue(str_contains(self::render($complete, 'toon', 1), 'files:'), 'Messages should win over code when the budget is too small for both.');
    }

    private static function assertListKeepsBlockingIssuesAndCountsTheRest(): void
    {
        $many = [];
        for ($i = 1; $i <= 40; ++$i) {
            $many[] = self::listedIssue('/tmp/many.php', 'argument.type', 'Message ' . $i . ' ' . str_repeat('x', 60), [$i]);
        }
        $clusters = [
            self::cluster($many),
            self::cluster([self::listedIssue('/tmp/broken.php', 'class.notFound', 'Class Foo not found.', [9], IssueKind::UNKNOWN_CLASS)]),
            self::cluster([self::listedIssue(null, null, 'Invalid configuration.', [1], IssueKind::OTHER)]),
        ];
        $presentation = new PresentationResult('tool', '2.1.x', 42, 0, [], new TokenStats(0, 1500, false), omittedClusters: $clusters);

        $output = self::render($presentation, 'compact', 600);
        TestCase::assertTrue(
            str_contains($output, "\nwithout a file:\n  n/a Invalid configuration.\n/tmp/broken.php:\n  9 class.notFound Class Foo not found.\n/tmp/many.php:\n  1 argument.type Message 1 "),
            'What hides other errors should be listed first: ' . $output,
        );

        $shown = substr_count($output, ' argument.type Message ');
        TestCase::assertTrue($shown > 1 && $shown < 40, 'The budget should cut the list.');
        TestCase::assertTrue(str_contains($output, sprintf("omitted:\n  /tmp/many.php(%d) argument.type(%d):%d,%d", 40 - $shown, 40 - $shown, $shown + 1, $shown + 2)), 'The rest should be listed by rule and line.');
        TestCase::assertTrue(str_contains($output, sprintf('Incomplete report: %d issues are not shown.', 40 - $shown)), 'The report should say that it is incomplete.');
        TestCase::assertTrue(!str_contains($output, 'Every issue is listed'), 'A cut list should not claim to be complete.');
        TestCase::assertTrue(substr_count(self::render($presentation, 'compact', 1), 'n/a Invalid configuration.') === 1, 'The first issue should stay, whatever the budget is.');
    }

    private static function render(PresentationResult $presentation, string $mode, int $tokenBudget): string
    {
        $config = AgentFormatConfig::fromParameters(['tokenBudget' => $tokenBudget, 'outputMode' => $mode]);

        return SerializerFactory::forMode($config->outputMode)->serialize((new TokenBudgetReducer($config))->reduce($presentation));
    }

    /**
     * Agents often read only the last 80 lines, so a longer report costs them a second run of PHPStan.
     */
    private static function assertLongReportsBecomeListsWithDeclarations(): void
    {
        $report = static function (int $clusters, string $mode, int $tokenBudget = 12000): string {
            $all = [];
            for ($i = 1; $i <= $clusters; ++$i) {
                $issue = self::createIssue(id: 'i' . $i, snippetLines: ['a', 'b', 'c', 'd', 'e', 'f'], secondaryLocationLines: [], file: '/tmp/a.php')
                    ->withExtractedContext(null, new RelatedDefinition('/tmp/b.php', 10 * intdiv($i + 1, 2), 'x', 'method', ['public function x' . intdiv($i + 1, 2) . '(): void']));
                $all[] = new IssueCluster('c' . $i, 'nullable-propagation', 'argument.type', 'root', 'fix', 0.9, ['/tmp/a.php:20'], [$issue], 0, listedIssues: [self::listedIssue('/tmp/a.php', 'argument.type', 'Message ' . $i . '.', [20])]);
            }
            $config = AgentFormatConfig::fromParameters(['tokenBudget' => $tokenBudget, 'outputMode' => $mode]);

            return SerializerFactory::forMode($config->outputMode)->serialize((new TokenBudgetReducer($config))->reduce(new PresentationResult('tool', '2.1.x', $clusters, 0, $all, new TokenStats(0, $tokenBudget, false))));
        };

        $short = $report(3, 'toon');
        TestCase::assertTrue(str_contains($short, 'snippet:') && !str_contains($short, 'declarations'), 'A short report should show the code.');

        $long = $report(12, 'toon');
        TestCase::assertTrue(!str_contains($long, 'snippet:') && str_contains($long, 'Message 12.'), 'A report that is too long with code should list every issue: ' . $long);
        TestCase::assertTrue(str_contains($long, "declarations[6]{location,code}:\n  \"/tmp/b.php:10\",\"public function x1(): void\"\n  \"/tmp/b.php:20\""), 'Each declaration should be listed once, in line order: ' . $long);
        TestCase::assertTrue(substr_count($long, "\n") < 75, 'The list should be short enough to be read at once.');

        TestCase::assertTrue(str_contains($report(30, 'compact'), "\ndef: /tmp/b.php:10 public function x1(): void\n"), 'Compact text should show the declarations.');
        TestCase::assertTrue(str_contains($report(12, 'markdown'), "## Declarations\n- `/tmp/b.php:10` public function x1(): void\n"), 'Markdown should show the declarations.');

        $veryLong = $report(70, 'toon');
        TestCase::assertTrue(str_contains($veryLong, 'Message 70.') && !str_contains($veryLong, 'declarations'), 'Declarations should not make a list longer than agents read at once.');

        preg_match('/estimatedTokens: (\d+)/', $long, $tokens);
        $tight = $report(12, 'toon', (int) ($tokens[1] ?? 0) - 5);
        TestCase::assertTrue(str_contains($tight, 'Message 12.') && !str_contains($tight, 'declarations'), 'Issues should be worth more than declarations: ' . $tight);
        TestCase::assertTrue(!str_contains($report(12, 'json'), 'listedIssues') && substr_count($report(12, 'json'), '"clusterId"') === 12, 'JSON should keep its clusters.');
    }

    private static function assertLargeBudgetKeepsFullContext(): void
    {
        $presentation = self::createPresentation([self::createIssue(
            id: 'id1',
            snippetLines: ['a', 'b', 'c', 'd'],
            secondaryLocationLines: [3],
        )]);

        $reduced = (new TokenBudgetReducer(AgentFormatConfig::fromParameters(['tokenBudget' => 1000])))->reduce($presentation);

        TestCase::assertTrue($reduced->tokenStats->wasReduced === false, 'Large token budgets should keep the original payload intact.');
        TestCase::assertSame(1, count($reduced->clusters[0]->representativeIssues[0]->secondaryLocations), 'Large token budgets should keep secondary locations.');
        TestCase::assertSame(['a', 'b', 'c', 'd'], $reduced->clusters[0]->representativeIssues[0]->snippet->lines, 'Large token budgets should keep full snippets.');
    }

    private static function assertReducerRemovesSecondaryLocationsBeforeOtherContext(): void
    {
        $presentation = self::createPresentation([self::createIssue(
            id: 'id1',
            snippetLines: ['a', 'b', 'c', 'd'],
            secondaryLocationLines: [3],
        )]);

        $reduced = (new TokenBudgetReducer(AgentFormatConfig::fromParameters(['tokenBudget' => 1, 'outputMode' => 'json'])))->reduce($presentation);

        TestCase::assertTrue($reduced->tokenStats->wasReduced, 'Reducer should mark reduced presentation.');
        TestCase::assertSame('root', $reduced->clusters[0]->rootCauseSummary, 'Root cause summary must be preserved.');
        TestCase::assertSame('fix', $reduced->clusters[0]->repairStrategySummary, 'Repair strategy must be preserved.');
        TestCase::assertSame(0, count($reduced->clusters[0]->representativeIssues[0]->secondaryLocations), 'Secondary locations should be removed first.');
    }

    private static function assertReducerShrinksSnippetsBeforeDroppingRepresentatives(): void
    {
        $presentation = self::createPresentation([self::createIssue(
            id: 'id2',
            snippetLines: ['first', 'second', 'third', 'fourth'],
            secondaryLocationLines: [],
        )]);

        $reduced = (new TokenBudgetReducer(AgentFormatConfig::fromParameters(['tokenBudget' => 1, 'outputMode' => 'json'])))->reduce($presentation);

        TestCase::assertSame(['third'], $reduced->clusters[0]->representativeIssues[0]->snippet->lines, 'Tiny token budgets should collapse snippets to the highlighted line.');
        TestCase::assertSame(20, $reduced->clusters[0]->representativeIssues[0]->snippet->startLine, 'Collapsed snippets should start at the issue location line.');
        TestCase::assertSame(20, $reduced->clusters[0]->representativeIssues[0]->snippet->highlightLine, 'Collapsed snippets should highlight the issue location line.');
    }

    private static function assertReducerDropsExtraRepresentativeIssuesWhenNeeded(): void
    {
        $presentation = self::createPresentation([
            self::createIssue(id: 'id3', snippetLines: ['a'], secondaryLocationLines: []),
            self::createIssue(id: 'id4', snippetLines: ['b'], secondaryLocationLines: []),
        ]);

        $reduced = (new TokenBudgetReducer(AgentFormatConfig::fromParameters(['tokenBudget' => 1, 'outputMode' => 'json'])))->reduce($presentation);

        TestCase::assertSame(1, count($reduced->clusters[0]->representativeIssues), 'Reducer should drop extra representative issues only as a last resort.');
        TestCase::assertSame('id3', $reduced->clusters[0]->representativeIssues[0]->id, 'Reducer should keep the first representative issue when trimming.');
        TestCase::assertSame(1, $reduced->clusters[0]->suppressedDuplicateCount, 'Reducer should convert trimmed representatives into suppressed duplicates.');
        TestCase::assertSame(1, $reduced->suppressedDuplicates, 'Presentation totals should stay aligned with trimmed representative issues.');
    }

    /**
     * @param list<AgentIssue> $issues
     */
    private static function createPresentation(array $issues): PresentationResult
    {
        $cluster = new IssueCluster('c1', 'nullable-propagation', 'nullable.mismatch', 'root', 'fix', 0.9, ['/tmp/a.php:20'], $issues, 0);

        return new PresentationResult('tool', '2.1.x', count($issues), 0, [$cluster], new TokenStats(0, 1, false));
    }

    /**
     * @param list<string> $snippetLines
     * @param list<int> $secondaryLocationLines
     */
    private static function createIssue(string $id, array $snippetLines, array $secondaryLocationLines, string $file = '/tmp/a.php'): AgentIssue
    {
        $secondaryLocations = [];
        foreach ($secondaryLocationLines as $line) {
            $secondaryLocations[] = new FileLocation('/tmp/b.php', $line);
        }

        return new AgentIssue(
            id: $id,
            message: 'Nullable string given.',
            ruleIdentifier: 'nullable.mismatch',
            location: new FileLocation($file, 20),
            symbolContext: new SymbolContext(null, null, null, null, null, null, null, null),
            snippet: new CodeSnippet(18, 20, $snippetLines),
            contextTrace: new ContextTrace([]),
            fixHint: new FixHint('nullable reaches strict type', 'guard for null'),
            secondaryLocations: $secondaryLocations,
        );
    }
}
