<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Dto;

use Voku\PhpstanAgentFormat\Classification\IssueKind;

final readonly class IssueCluster
{
    /**
     * @param list<string> $affectedFiles File references formatted as path:line.
     * @param list<AgentIssue> $representativeIssues Issues with full context.
     * @param int $suppressedDuplicateCount Issues that only repeat a visible message; their lines are in $affectedFiles.
     * @param list<AgentIssue> $additionalIssues Further distinct messages, reported without context.
     * @param array<string, int> $issuesPerFile
     * @param int $additionalIssuesOmitted Distinct messages that are only counted; their lines are in $affectedFiles.
     * @param array<string, array<string, list<int>>> $linesPerRule One line per issue, by file and rule identifier ('' without one).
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
        public array $additionalIssues = [],
        public array $issuesPerFile = [],
        public int $additionalIssuesOmitted = 0,
        public array $linesPerRule = [],
    ) {
    }

    /**
     * Every issue of the cluster, shown or not.
     */
    public function issueCount(): int
    {
        return count($this->representativeIssues) + count($this->additionalIssues) + $this->additionalIssuesOmitted + $this->suppressedDuplicateCount;
    }

    public function isBlocking(): bool
    {
        $first = $this->representativeIssues[0] ?? null;

        return in_array($this->kind, IssueKind::BLOCKING, true)
            || ($first !== null && !$first->hasFile() && $this->kind !== IssueKind::STALE_IGNORE);
    }

    /**
     * @return array{
     *     clusterId: string,
     *     kind: string,
     *     ruleIdentifier: ?string,
     *     rootCauseSummary: string,
     *     repairStrategySummary: string,
     *     confidence: float,
     *     affectedFiles: list<string>,
     *     representativeIssues: list<array{
     *         id: string,
     *         message: string,
     *         ruleIdentifier: ?string,
     *         location: array{file: string, line: int},
     *         symbolContext: array{className: ?string, methodName: ?string, propertyName: ?string, functionName: ?string, parameterName: ?string, expectedType: ?string, inferredType: ?string, typeOrigin: ?string},
     *         snippet: array{startLine: int, highlightLine: int, lines: list<string>},
     *         contextTrace: array{hops: list<array{kind:string,location: array{file: string, line: int}, summary: string, symbol: ?string, ruleIdentifier: ?string}>},
     *         rootCauseSummary: string,
     *         repairStrategySummary: string,
     *         secondaryLocations: list<array{file: string, line: int}>
     *     }>,
     *     suppressedDuplicateCount: int,
     *     issueCount: int,
     *     additionalIssues?: list<array{message: string, ruleIdentifier: ?string, location: array{file: string, line: int}, tip?: string, fixable?: bool, ignorable?: false}>,
     *     additionalIssuesOmitted?: int
     * }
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
            'issueCount' => $this->issueCount(),
        ];

        if ($this->additionalIssues !== []) {
            $result['additionalIssues'] = array_map(static fn (AgentIssue $issue): array => $issue->toBriefArray(), $this->additionalIssues);
        }

        if ($this->additionalIssuesOmitted > 0) {
            $result['additionalIssuesOmitted'] = $this->additionalIssuesOmitted;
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
            additionalIssues: $this->additionalIssues,
            issuesPerFile: $this->issuesPerFile,
            additionalIssuesOmitted: $this->additionalIssuesOmitted,
            linesPerRule: $this->linesPerRule,
        );
    }

    /**
     * Keeps full context for the first issue only. Other distinct messages become additional issues up to the limit;
     * repeats and the rest are counted.
     */
    public function withSingleRepresentative(int $maxAdditionalIssues): self
    {
        $first = $this->representativeIssues[0] ?? null;
        if ($first === null) {
            return $this;
        }

        $seen = [$first->ruleIdentifier . '|' . $first->message => true];
        $additional = [];
        $suppressed = $this->suppressedDuplicateCount;
        foreach (array_slice($this->representativeIssues, 1) as $issue) {
            $signature = $issue->ruleIdentifier . '|' . $issue->message;
            if (isset($seen[$signature])) {
                ++$suppressed;
                continue;
            }
            $seen[$signature] = true;
            $additional[] = $issue;
        }

        $additional = [...$additional, ...$this->additionalIssues];
        $visible = array_slice($additional, 0, $maxAdditionalIssues);

        return new self(
            clusterId: $this->clusterId,
            kind: $this->kind,
            ruleIdentifier: $this->ruleIdentifier,
            rootCauseSummary: $this->rootCauseSummary,
            repairStrategySummary: $this->repairStrategySummary,
            confidence: $this->confidence,
            affectedFiles: $this->affectedFiles,
            representativeIssues: [$first],
            suppressedDuplicateCount: $suppressed,
            additionalIssues: $visible,
            issuesPerFile: $this->issuesPerFile,
            additionalIssuesOmitted: $this->additionalIssuesOmitted + count($additional) - count($visible),
            linesPerRule: $this->linesPerRule,
        );
    }
}
