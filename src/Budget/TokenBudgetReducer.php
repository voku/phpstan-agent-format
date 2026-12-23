<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Budget;

use Voku\PhpstanAgentFormat\Classification\IssueKind;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\CodeSnippet;
use Voku\PhpstanAgentFormat\Dto\IssueCluster;
use Voku\PhpstanAgentFormat\Dto\ListedIssue;
use Voku\PhpstanAgentFormat\Dto\Notice;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Dto\RelatedDefinition;
use Voku\PhpstanAgentFormat\Dto\TokenStats;
use Voku\PhpstanAgentFormat\Serializer\JsonAgentSerializer;
use Voku\PhpstanAgentFormat\Serializer\NdjsonAgentSerializer;
use Voku\PhpstanAgentFormat\Serializer\SerializerFactory;

/**
 * Makes the serialized report fit into tokenBudget.
 *
 * Clusters are ordered by importance, so detail is removed from the end: an agent works from the top and gets the rest
 * with full context on the next run. Whatever is dropped completely is moved to the omitted issues, never lost.
 *
 * In the formats for agents, every message is worth more than the code around a few of them. If the clusters cannot show
 * all messages, or if they are longer than agents read at once, the report lists every issue once by file instead.
 */
final readonly class TokenBudgetReducer
{
    /** The low end of what real reports measure (o200k tokenizer), so that the budget is a limit and not an average. */
    private const BYTES_PER_TOKEN = 3.2;
    private const BYTES_PER_TOKEN_JSON = 4.8;
    private const BYTES_PER_TOKEN_LIST = 3.9;

    private const MINIMAL_ADDITIONAL_ISSUES = 5;

    /**
     * Agents often read only the end of the output, mostly with `2>&1 | tail -80`, and run PHPStan again if the start is
     * missing. The rest is for PHPStan itself: it prints 17 lines of instructions if it detects an agent.
     */
    private const MAX_LINES_AT_ONCE = 60;

    private AgentSerializerInterface $serializer;
    private bool $isForPrograms;

    public function __construct(private AgentFormatConfig $config, ?AgentSerializerInterface $serializer = null)
    {
        $this->serializer = $serializer ?? SerializerFactory::forMode($config->outputMode);
        $this->isForPrograms = $this->serializer instanceof JsonAgentSerializer || $this->serializer instanceof NdjsonAgentSerializer;
    }

    public function reduce(PresentationResult $presentation): PresentationResult
    {
        // Same digits as the final numbers, so filling them in does not change the size noticeably.
        $presentation = $presentation->withClusters(
            $presentation->clusters,
            $this->suppressedDuplicates($presentation->clusters),
            new TokenStats($this->config->tokenBudget, $this->config->tokenBudget, false),
        );

        $budget = $this->budget($presentation);
        $needsList = !$this->isForPrograms && ($this->hidesMessages($presentation) || ($presentation->clusters !== [] && !$this->isReadAtOnce($presentation)));
        if (!$needsList && $this->bytes($presentation) <= $budget) {
            return $this->finish($presentation, false);
        }

        if ($this->isForPrograms) {
            foreach ([$this->focus(...), $this->minimize(...)] as $reduction) {
                $presentation = $this->reduceFromTheEnd($presentation, $budget, $reduction);
            }

            return $this->finish($this->omitFromTheEnd($this->reduceNotices($presentation, $budget), $budget), true);
        }

        if (!$needsList) {
            $focused = $this->reduceNotices($this->reduceFromTheEnd($presentation, $budget, $this->focus(...)), $budget);
            if ($this->bytes($focused) <= $budget) {
                return $this->finish($focused, true);
            }
        }

        return $this->finish($this->listIssues($presentation), true);
    }

    private function hidesMessages(PresentationResult $presentation): bool
    {
        return $presentation->omittedClusters !== []
            || array_filter($presentation->clusters, static fn (IssueCluster $cluster): bool => $cluster->additionalIssuesOmitted > 0) !== [];
    }

    private function isReadAtOnce(PresentationResult $presentation): bool
    {
        // Notices are advisory, so they do not decide how the issues are shown.
        $report = $this->serializer->serialize($presentation->withNotices([], $presentation->tokenStats));

        return substr_count(rtrim($report), "\n") < self::MAX_LINES_AT_ONCE;
    }

    /**
     * Every issue once by file. What does not fit is omitted from the end, but at least one issue always stays.
     */
    private function listIssues(PresentationResult $presentation): PresentationResult
    {
        $issues = $this->sortByFile([...$presentation->clusters, ...$presentation->omittedClusters]);
        $list = $presentation->withListedIssues($issues, []);
        $budget = $this->budget($list);

        $withDeclarations = $presentation->withListedIssues($issues, [], $this->declarations($presentation->clusters));
        if ($this->bytes($withDeclarations) <= $budget && $this->isReadAtOnce($withDeclarations)) {
            return $withDeclarations;
        }

        $list = $this->reduceNotices($list, $budget);

        $fits = 1;
        $tooMany = count($issues) + 1;
        if ($this->bytes($list) <= $budget) {
            return $list;
        }

        while ($tooMany - $fits > 1) {
            $middle = intdiv($fits + $tooMany, 2);
            if ($this->bytes($list->withListedIssues(array_slice($issues, 0, $middle), array_slice($issues, $middle))) <= $budget) {
                $fits = $middle;
            } else {
                $tooMany = $middle;
            }
        }

        return $list->withListedIssues(array_slice($issues, 0, $fits), array_slice($issues, $fits));
    }

    /**
     * What an agent would otherwise have to search for: the declarations of the called or accessed symbols, each once.
     *
     * @param list<IssueCluster> $clusters
     * @return list<RelatedDefinition>
     */
    private function declarations(array $clusters): array
    {
        $declarations = [];
        foreach ($clusters as $cluster) {
            foreach ($cluster->representativeIssues as $issue) {
                $declaration = $issue->relatedDefinition;
                if ($declaration?->relation === RelatedDefinition::RELATION_TARGET && !$declaration->surrounds($issue->location)) {
                    $declarations[$declaration->file . ':' . $declaration->line] ??= $declaration;
                }
            }
        }
        ksort($declarations, SORT_NATURAL);

        return array_values($declarations);
    }

    /**
     * Files with blocking issues first, then the ones with the most issues. In a file, the issues are in line order.
     *
     * @param list<IssueCluster> $clusters
     * @return list<ListedIssue>
     */
    private function sortByFile(array $clusters): array
    {
        $files = [];
        $order = [];
        foreach ($clusters as $cluster) {
            foreach ($cluster->listedIssues as $issue) {
                $file = $issue->file ?? '';
                $files[$file][] = $issue;
                $isBlocking = $issue->file === null || in_array($issue->kind, IssueKind::BLOCKING, true);
                $order[$file] = [($order[$file][0] ?? false) || $isBlocking, ($order[$file][1] ?? 0) + count($issue->lines)];
            }
        }

        ksort($files);
        uksort($files, static fn (string $a, string $b): int => $order[$b] <=> $order[$a]);

        foreach ($files as &$issues) {
            usort($issues, static fn (ListedIssue $a, ListedIssue $b): int =>
                [min($a->lines), $a->ruleIdentifier, $a->message] <=> [min($b->lines), $b->ruleIdentifier, $b->message]);
        }
        unset($issues);

        return array_merge(...array_values($files));
    }

    /**
     * First step: keep every issue and the target declaration, drop what an agent can read in the file itself.
     */
    private function focus(IssueCluster $cluster): IssueCluster
    {
        return $cluster->withRepresentativeIssues(
            array_map(static function (AgentIssue $issue): AgentIssue {
                $snippet = $issue->snippet;
                $line = $snippet->lines[$snippet->highlightLine - $snippet->startLine] ?? ($snippet->lines[0] ?? '');

                return $issue
                    ->withExtractedContext(null, $issue->relatedDefinition)
                    ->withSecondaryLocations([])
                    ->withSnippet(new CodeSnippet($issue->location->line, $issue->location->line, [$line]));
            }, $cluster->representativeIssues),
            $cluster->suppressedDuplicateCount,
        );
    }

    /**
     * Second step: one issue with its line of code, a few other messages, the rest as line numbers.
     */
    private function minimize(IssueCluster $cluster): IssueCluster
    {
        $cluster = $this->focus($cluster)->withSingleRepresentative(self::MINIMAL_ADDITIONAL_ISSUES);

        return $cluster->withRepresentativeIssues(
            array_map(static fn (AgentIssue $issue): AgentIssue => $issue->withoutExtractedContext(), $cluster->representativeIssues),
            $cluster->suppressedDuplicateCount,
        );
    }

    /**
     * @param callable(IssueCluster): IssueCluster $reduction
     */
    private function reduceFromTheEnd(PresentationResult $presentation, int $budget, callable $reduction): PresentationResult
    {
        $clusters = $presentation->clusters;
        $bytes = $this->bytes($presentation);

        for ($i = count($clusters) - 1; $i >= 0 && $bytes > $budget; --$i) {
            $reduced = $reduction($clusters[$i]);
            $bytes -= $this->clusterBytes($presentation, $clusters[$i]) - $this->clusterBytes($presentation, $reduced);
            $clusters[$i] = $reduced;
        }

        return $this->withClusters($presentation, array_values($clusters));
    }

    /**
     * Notices are advisory: drop their text, then the notices, before any PHPStan issue.
     */
    private function reduceNotices(PresentationResult $presentation, int $budget): PresentationResult
    {
        if ($presentation->notices === [] || $this->bytes($presentation) <= $budget) {
            return $presentation;
        }

        $notices = array_map(static fn (Notice $notice): Notice => $notice->withoutMessage(), $presentation->notices);
        $presentation = $presentation->withNotices($notices, $presentation->tokenStats);

        $suppressed = 0;
        while ($notices !== [] && $this->bytes($presentation) > $budget) {
            array_pop($notices);
            $presentation = $presentation->withNotices($notices, $presentation->tokenStats, ++$suppressed);
        }

        return $presentation;
    }

    /**
     * Last step. The most important cluster always stays, even if it exceeds the budget on its own.
     */
    private function omitFromTheEnd(PresentationResult $presentation, int $budget): PresentationResult
    {
        $bytes = $this->bytes($presentation);

        while ($bytes > $budget && count($presentation->clusters) > 1) {
            $clusters = $presentation->clusters;
            $omitted = $presentation->omittedClusters;

            do {
                $cluster = array_pop($clusters);
                $bytes -= $this->clusterBytes($presentation, $cluster);
                array_unshift($omitted, $cluster);
            } while ($bytes > $budget && count($clusters) > 1);

            $presentation = $this->withClusters($presentation->withOmittedClusters($omitted), $clusters);

            // The list of omitted files needs space as well.
            $bytes = $this->bytes($presentation);
        }

        return $presentation;
    }

    private function finish(PresentationResult $presentation, bool $wasReduced): PresentationResult
    {
        return $presentation->withClusters($presentation->clusters, $presentation->suppressedDuplicates, new TokenStats(
            estimatedTokens: (int) ceil($this->bytes($presentation) / $this->bytesPerToken($presentation)),
            tokenBudget: $this->config->tokenBudget,
            wasReduced: $wasReduced,
        ));
    }

    private function budget(PresentationResult $presentation): int
    {
        $bytes = $this->config->tokenBudget * $this->bytesPerToken($presentation);

        return $bytes < PHP_INT_MAX ? (int) $bytes : PHP_INT_MAX;
    }

    private function bytesPerToken(PresentationResult $presentation): float
    {
        if ($this->isForPrograms) {
            return self::BYTES_PER_TOKEN_JSON;
        }

        return $presentation->listedIssues !== [] ? self::BYTES_PER_TOKEN_LIST : self::BYTES_PER_TOKEN;
    }

    private function bytes(PresentationResult $presentation): int
    {
        return strlen($this->serializer->serialize($presentation));
    }

    private function clusterBytes(PresentationResult $presentation, IssueCluster $cluster): int
    {
        $empty = $presentation->withOmittedClusters([])->withNotices([], $presentation->tokenStats)->withClusters([], 0, $presentation->tokenStats);

        return $this->bytes($empty->withClusters([$cluster], 0, $presentation->tokenStats)) - $this->bytes($empty);
    }

    /**
     * @param list<IssueCluster> $clusters
     */
    private function withClusters(PresentationResult $presentation, array $clusters): PresentationResult
    {
        return $presentation->withClusters($clusters, $this->suppressedDuplicates($clusters), $presentation->tokenStats);
    }

    /**
     * @param list<IssueCluster> $clusters
     */
    private function suppressedDuplicates(array $clusters): int
    {
        return array_sum(array_map(static fn (IssueCluster $cluster): int => $cluster->suppressedDuplicateCount, $clusters));
    }
}
