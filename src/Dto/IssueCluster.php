<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Dto;

/**
 * @phpstan-import-type AgentIssueArray from AgentIssue
 * @phpstan-type IssueClusterArray array{
 *     clusterId: string,
 *     kind: string,
 *     ruleIdentifier: ?string,
 *     rootCauseSummary: string,
 *     repairStrategySummary: string,
 *     confidence: float,
 *     affectedFiles: list<string>,
 *     representativeIssues: list<AgentIssueArray>,
 *     suppressedDuplicateCount: int,
 *     fixableCount?: int
 * }
 */
final readonly class IssueCluster
{
    /**
     * @param list<string> $affectedFiles File references formatted as path:line.
     * @param list<AgentIssue> $representativeIssues
     * @param int $fixableCount fixable issues of the whole cluster, representative or suppressed
     */
    public function __construct(
        public string $clusterId,
        public string $kind,
        public ?string $ruleIdentifier,
        public string $rootCauseSummary,
        public string $repairStrategySummary,
        public float $confidence,
        public array $affectedFiles,
        public array $representativeIssues,
        public int $suppressedDuplicateCount,
        public int $fixableCount = 0,
    ) {
    }

    /**
     * @return IssueClusterArray
     */
    public function toArray(): array
    {
        $representativeIssues = [];
        foreach ($this->representativeIssues as $issue) {
            $representativeIssues[] = $issue->toArray();
        }

        $result = [
            'clusterId' => $this->clusterId,
            'kind' => $this->kind,
            'ruleIdentifier' => $this->ruleIdentifier,
            'rootCauseSummary' => $this->rootCauseSummary,
            'repairStrategySummary' => $this->repairStrategySummary,
            'confidence' => $this->confidence,
            'affectedFiles' => $this->affectedFiles,
            'representativeIssues' => $representativeIssues,
            'suppressedDuplicateCount' => $this->suppressedDuplicateCount,
        ];

        if ($this->fixableCount > 0) {
            $result['fixableCount'] = $this->fixableCount;
        }

        return $result;
    }

    /**
     * @param list<AgentIssue> $representativeIssues
     */
    public function withRepresentativeIssues(array $representativeIssues, int $suppressedDuplicateCount): self
    {
        return new self(
            clusterId: $this->clusterId,
            kind: $this->kind,
            ruleIdentifier: $this->ruleIdentifier,
            rootCauseSummary: $this->rootCauseSummary,
            repairStrategySummary: $this->repairStrategySummary,
            confidence: $this->confidence,
            affectedFiles: $this->affectedFiles,
            representativeIssues: $representativeIssues,
            suppressedDuplicateCount: $suppressedDuplicateCount,
            fixableCount: $this->fixableCount,
        );
    }
}
