<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Cluster;

use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\FileLocation;
use Voku\PhpstanAgentFormat\Dto\IssueCluster;
use Voku\PhpstanAgentFormat\Support\IssueClassifier;

final readonly class IssueClusterer
{
    /**
     * PHPStan identifier families that are stable enough to use as clustering buckets
     * before falling back to exact identifiers or message heuristics.
     *
     * @var array<string, string>
     */
    private const IDENTIFIER_FAMILY_GROUPS = [
        'missingType' => 'missingType',
        'nullableType' => 'nullableType',
        'nullCoalesce' => 'nullCoalesce',
        'nullsafe' => 'nullsafe',
        'offsetAccess' => 'offsetAccess',
    ];

    public function __construct(private AgentFormatConfig $config)
    {
    }

    /**
     * @param list<AgentIssue> $issues
     * @return list<IssueCluster> no more than maxClusters
     */
    public function cluster(array $issues): array
    {
        return array_slice($this->clusterAll($issues), 0, $this->config->maxClusters);
    }

    /**
     * @param list<AgentIssue> $issues
     * @return list<IssueCluster>
     */
    public function clusterAll(array $issues): array
    {
        $groups = [];

        foreach ($issues as $issue) {
            $kind = $this->detectKind($issue);
            $symbol = $issue->symbolContext->methodName ?? $issue->symbolContext->propertyName ?? $issue->symbolContext->className ?? '_none';
            $lineBucket = (string) floor($issue->location->line / 10);
            if ($issue->traitUser !== null) {
                // PHPStan repeats the error for each class that uses the trait; only that class differs in the message.
                $symbol = preg_replace('/(?<![\\\\\w])' . preg_quote($issue->traitUser, '/') . '(?![\\\\\w])/', 'self', $issue->message);
                $lineBucket = 'line ' . $issue->location->line;
            }
            $groupingIdentifier = $this->groupingIdentifier($issue->ruleIdentifier);
            $key = implode('|', [
                $kind,
                $groupingIdentifier,
                $symbol,
                $issue->location->file,
                $lineBucket,
                $this->groupingTypeOrigin($issue->symbolContext->typeOrigin),
            ]);

            $groups[$key][] = $issue;
        }

        ksort($groups);
        $clusters = [];

        foreach ($groups as $key => $group) {
            usort($group, static fn (AgentIssue $a, AgentIssue $b): int => $a->id <=> $b->id);
            $kind = $this->detectKind($group[0]);
            $rep = array_slice($group, 0, $this->config->maxIssuesPerCluster);
            $suppressed = max(0, count($group) - count($rep));
            $affectedFiles = array_values(array_unique(array_map(
                static fn (AgentIssue $issue): string => $issue->location->file . ':' . $issue->location->line,
                array_filter($group, static fn (AgentIssue $issue): bool => $issue->location->file !== FileLocation::UNKNOWN_FILE),
            )));
            sort($affectedFiles);

            $clusters[] = new IssueCluster(
                clusterId: substr(sha1($key), 0, 12),
                kind: $kind,
                ruleIdentifier: $group[0]->ruleIdentifier,
                rootCauseSummary: $group[0]->fixHint->rootCauseSummary,
                repairStrategySummary: $group[0]->fixHint->repairStrategySummary,
                confidence: min(1.0, 0.55 + (count($group) * 0.05)),
                affectedFiles: $affectedFiles,
                representativeIssues: $rep,
                suppressedDuplicateCount: $suppressed,
                fixableCount: count(array_filter($group, static fn (AgentIssue $issue): bool => $issue->fixable)),
            );
        }

        usort(
            $clusters,
            static fn (IssueCluster $a, IssueCluster $b): int => [$b->suppressedDuplicateCount, $a->clusterId] <=> [$a->suppressedDuplicateCount, $b->clusterId]
        );

        return $clusters;
    }

    private function detectKind(AgentIssue $issue): string
    {
        return IssueClassifier::kind($issue->message, $issue->ruleIdentifier, $issue->symbolContext);
    }

    private function groupingIdentifier(?string $ruleIdentifier): string
    {
        $identifierGroup = $this->identifierGroup($ruleIdentifier);

        if ($identifierGroup !== null && isset(self::IDENTIFIER_FAMILY_GROUPS[$identifierGroup])) {
            return self::IDENTIFIER_FAMILY_GROUPS[$identifierGroup];
        }

        return $ruleIdentifier ?? '_rule';
    }

    private function identifierGroup(?string $ruleIdentifier): ?string
    {
        if ($ruleIdentifier === null || $ruleIdentifier === '') {
            return null;
        }

        $parts = explode('.', $ruleIdentifier, 2);

        return $parts[0] !== '' ? $parts[0] : null;
    }

    private function groupingTypeOrigin(?string $typeOrigin): string
    {
        $group = $this->identifierGroup($typeOrigin);

        if ($group !== null && isset(self::IDENTIFIER_FAMILY_GROUPS[$group])) {
            return self::IDENTIFIER_FAMILY_GROUPS[$group];
        }

        return $typeOrigin ?? '_origin';
    }
}
