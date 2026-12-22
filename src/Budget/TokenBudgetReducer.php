<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Budget;

use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\CodeSnippet;
use Voku\PhpstanAgentFormat\Dto\IssueCluster;
use Voku\PhpstanAgentFormat\Dto\Notice;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Dto\TokenStats;
use Voku\PhpstanAgentFormat\Serializer\JsonAgentSerializer;
use Voku\PhpstanAgentFormat\Serializer\NdjsonAgentSerializer;
use Voku\PhpstanAgentFormat\Serializer\SerializerFactory;

/**
 * Makes the serialized report fit into tokenBudget.
 *
 * Clusters are ordered by importance, so detail is removed from the end: an agent works from the top and gets the rest
 * with full context on the next run. Whatever is dropped completely is moved to the omitted clusters, never lost.
 */
final readonly class TokenBudgetReducer
{
    /** The low end of what real reports measure (o200k tokenizer), so that the budget is a limit and not an average. */
    private const BYTES_PER_TOKEN = 3.2;
    private const BYTES_PER_TOKEN_JSON = 4.8;

    private const MINIMAL_ADDITIONAL_ISSUES = 5;

    private AgentSerializerInterface $serializer;
    private float $bytesPerToken;

    public function __construct(private AgentFormatConfig $config, ?AgentSerializerInterface $serializer = null)
    {
        $this->serializer = $serializer ?? SerializerFactory::forMode($config->outputMode);
        $this->bytesPerToken = $this->serializer instanceof JsonAgentSerializer || $this->serializer instanceof NdjsonAgentSerializer
            ? self::BYTES_PER_TOKEN_JSON
            : self::BYTES_PER_TOKEN;
    }

    public function reduce(PresentationResult $presentation): PresentationResult
    {
        $bytes = $this->config->tokenBudget * $this->bytesPerToken;
        $budget = $bytes < PHP_INT_MAX ? (int) $bytes : PHP_INT_MAX;

        // Same digits as the final numbers, so filling them in does not change the size noticeably.
        $presentation = $presentation->withClusters(
            $presentation->clusters,
            $this->suppressedDuplicates($presentation->clusters),
            new TokenStats($this->config->tokenBudget, $this->config->tokenBudget, false),
        );
        if ($this->bytes($presentation) <= $budget) {
            return $this->finish($presentation, false);
        }

        foreach ([$this->focus(...), $this->minimize(...)] as $reduction) {
            $presentation = $this->reduceFromTheEnd($presentation, $budget, $reduction);
        }

        $presentation = $this->reduceNotices($presentation, $budget);
        $presentation = $this->omitFromTheEnd($presentation, $budget);

        return $this->finish($presentation, true);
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
            estimatedTokens: (int) ceil($this->bytes($presentation) / $this->bytesPerToken),
            tokenBudget: $this->config->tokenBudget,
            wasReduced: $wasReduced,
        ));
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
