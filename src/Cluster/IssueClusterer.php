<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Cluster;

use Voku\PhpstanAgentFormat\Classification\IssueClassifier;
use Voku\PhpstanAgentFormat\Classification\IssueKind;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\IssueCluster;
use Voku\PhpstanAgentFormat\Dto\ListedIssue;
use Voku\PhpstanAgentFormat\Support\ProjectPath;

/**
 * Groups issues that one change is likely to fix, ordered by what an agent should look at first.
 *
 * Cluster ids contain no line numbers, so an id survives unrelated edits and disappears when the cluster is fixed.
 */
final readonly class IssueClusterer
{
    /** Kinds for which the same message in several places means "one symbol to fix or replace". */
    private const CROSS_FILE_KINDS = [
        IssueKind::NULLABLE,
        IssueKind::UNDEFINED_MEMBER,
        IssueKind::GENERIC_DRIFT,
        IssueKind::SHAPE_DRIFT,
        IssueKind::INCOMPATIBLE_OVERRIDE,
        IssueKind::EXTRA_ARGUMENTS,
        IssueKind::OTHER,
    ];

    /** PHPStan continues with `mixed` after these, so a mixed error on the same line disappears with them. */
    private const CAUSES_MIXED = [IssueKind::UNDEFINED_MEMBER, IssueKind::UNKNOWN_CLASS];

    /** The same rule in this many functions of one file is a systematic problem, not a list of separate ones. */
    private const SYSTEMATIC_THRESHOLD = 5;

    /** Keeps one huge cluster from filling the report. The rest is counted and listed by line. */
    private const MAX_ADDITIONAL_ISSUES = 20;

    public function __construct(
        private AgentFormatConfig $config,
        private IssueClassifier $classifier = new IssueClassifier(),
        private ProjectPath $projectPath = new ProjectPath(),
    ) {
    }

    /**
     * Returns every cluster. Limiting the report is up to the caller, which must say what it left out.
     *
     * @param list<AgentIssue> $issues
     * @return list<IssueCluster>
     */
    public function cluster(array $issues): array
    {
        $crossFileMessages = $this->crossFileMessages($issues);
        $causesByLine = [];
        foreach ($issues as $issue) {
            if ($issue->hasFile() && in_array($this->classifier->classifyIssue($issue), self::CAUSES_MIXED, true)) {
                $causesByLine[$issue->location->file . ':' . $issue->location->line] ??= $this->key($issue, $crossFileMessages);
            }
        }

        $groups = [];
        foreach ($issues as $issue) {
            $key = $this->classifier->classifyIssue($issue) === IssueKind::UNTYPED_MIXED
                ? $causesByLine[$issue->location->file . ':' . $issue->location->line] ?? null
                : null;
            $groups[$key ?? $this->key($issue, $crossFileMessages)][] = $issue;
        }

        $clusters = [];
        foreach ($this->mergeSystematicIssues($groups) as $key => $group) {
            $clusters[] = $this->buildCluster($key, $group);
        }

        usort($clusters, $this->compare(...));

        return $clusters;
    }

    /**
     * @param array<string, non-empty-list<AgentIssue>> $groups
     * @return array<string, non-empty-list<AgentIssue>>
     */
    private function mergeSystematicIssues(array $groups): array
    {
        $singlesByRule = [];
        foreach ($groups as $key => $group) {
            $issue = $group[0];
            $kind = $this->classifier->classifyIssue($issue);
            if (count($group) === 1 && $issue->hasFile() && !in_array($kind, IssueKind::BLOCKING, true)) {
                $file = $this->projectPath->relative($issue->location->file);
                $singlesByRule[implode('|', ['systematic', $kind, $issue->ruleIdentifier ?? '_rule', $file])][$key] = $issue;
            }
        }

        foreach ($singlesByRule as $systematicKey => $issues) {
            if (count($issues) >= self::SYSTEMATIC_THRESHOLD) {
                $groups = array_diff_key($groups, $issues);
                $groups[$systematicKey] = array_values($issues);
            }
        }

        return $groups;
    }

    /**
     * @param non-empty-list<AgentIssue> $group
     */
    private function buildCluster(string $key, array $group): IssueCluster
    {
        // Consequences go last: the first issue names the cluster.
        usort($group, fn (AgentIssue $a, AgentIssue $b): int =>
            [$this->classifier->classifyIssue($a) === IssueKind::UNTYPED_MIXED, $a->location->file, $a->location->line, $a->message, $a->id]
            <=> [$this->classifier->classifyIssue($b) === IssueKind::UNTYPED_MIXED, $b->location->file, $b->location->line, $b->message, $b->id]);

        // Every distinct message must stay visible; only literal repeats may be suppressed.
        $distinct = [];
        $repeats = [];
        $seen = [];
        foreach ($group as $issue) {
            $signature = $issue->ruleIdentifier . '|' . $issue->message;
            if (isset($seen[$signature])) {
                $repeats[] = $issue;
                continue;
            }
            $seen[$signature] = true;
            $distinct[] = $issue;
        }

        $limit = $this->config->maxIssuesPerCluster;
        $representatives = array_slice([...$distinct, ...$repeats], 0, $limit);
        $additional = array_slice($distinct, $limit, self::MAX_ADDITIONAL_ISSUES);
        $additionalOmitted = max(0, count($distinct) - $limit - count($additional));

        $affectedFiles = [];
        foreach ($group as $issue) {
            $affectedFiles[$issue->location->file . ':' . $issue->location->line] = true;
        }
        $affectedFiles = array_keys($affectedFiles);
        sort($affectedFiles);

        return new IssueCluster(
            clusterId: substr(sha1($key), 0, 12),
            kind: $this->classifier->classifyIssue($group[0]),
            ruleIdentifier: $group[0]->ruleIdentifier,
            rootCauseSummary: $group[0]->fixHint->rootCauseSummary,
            repairStrategySummary: $group[0]->fixHint->repairStrategySummary,
            confidence: round(min(1.0, 0.55 + (count($group) * 0.05)), 2),
            affectedFiles: $affectedFiles,
            representativeIssues: $representatives,
            suppressedDuplicateCount: count($group) - count($representatives) - count($additional) - $additionalOmitted,
            additionalIssues: $additional,
            additionalIssuesOmitted: $additionalOmitted,
            listedIssues: $this->listedIssues($group),
        );
    }

    /**
     * @param non-empty-list<AgentIssue> $group
     * @return list<ListedIssue>
     */
    private function listedIssues(array $group): array
    {
        $issues = [];
        $lines = [];
        foreach ($group as $issue) {
            $key = implode('|', [$issue->hasFile() ? $issue->location->file : '', $issue->ruleIdentifier, $issue->message]);
            $issues[$key] ??= $issue;
            $lines[$key][] = $issue->location->line;
        }

        $result = [];
        foreach ($issues as $key => $issue) {
            $result[] = new ListedIssue(
                file: $issue->hasFile() ? $issue->location->file : null,
                ruleIdentifier: $issue->ruleIdentifier,
                message: $issue->message,
                lines: $lines[$key],
                kind: $this->classifier->classifyIssue($issue),
                fixHint: $issue->fixHint,
                tip: $issue->tip,
                fixable: $issue->fixable,
            );
        }

        return $result;
    }

    /**
     * Blocking clusters first, then the ones that remove the most issues, then file order.
     */
    private function compare(IssueCluster $a, IssueCluster $b): int
    {
        return [$b->isBlocking(), $b->issueCount(), $a->representativeIssues[0]->location->file, $a->representativeIssues[0]->location->line, $a->clusterId]
            <=> [$a->isBlocking(), $a->issueCount(), $b->representativeIssues[0]->location->file, $b->representativeIssues[0]->location->line, $b->clusterId];
    }

    /**
     * @param array<string, true> $crossFileMessages
     */
    private function key(AgentIssue $issue, array $crossFileMessages): string
    {
        $kind = $this->classifier->classifyIssue($issue);
        $rule = $issue->ruleIdentifier ?? '_rule';
        $file = $this->projectPath->relative($issue->location->file);
        $symbols = $issue->symbolContext;

        if (!$issue->hasFile()) {
            return implode('|', [$kind, $rule, $issue->message]);
        }

        if (isset($crossFileMessages[$rule . '|' . $issue->message])) {
            return implode('|', ['message', $kind, $rule, $issue->message]);
        }

        // Without a surrounding function the code shares the file scope.
        $scope = $file . '|' . ($issue->scope?->id() ?? '');
        $symbol = $symbols->methodName ?? $symbols->propertyName ?? $symbols->functionName ?? $symbols->className;

        return implode('|', match ($kind) {
            // One missing class breaks all of its users.
            IssueKind::UNKNOWN_CLASS => [$kind, $symbols->className ?? $issue->message],
            // Typing or cleaning up a file is one mechanical pass.
            IssueKind::MISSING_TYPE, IssueKind::STALE_IGNORE, IssueKind::SYNTAX_ERROR => [$kind, $file],
            // One untyped or nullable source usually causes several different rules to fail around it.
            IssueKind::UNTYPED_MIXED => [$kind, $scope],
            IssueKind::NULLABLE => [$kind, $scope, $symbols->inferredType ?? ''],
            // Each dead check is its own small fix.
            IssueKind::REDUNDANT_CONDITION => [$kind, $rule, $scope, $issue->message],
            default => [$kind, $rule, $scope, $symbols->inferredType ?? $symbol ?? $issue->message],
        });
    }

    /**
     * Messages about one project symbol that PHPStan reports in more than one function or file.
     *
     * @param list<AgentIssue> $issues
     * @return array<string, true>
     */
    private function crossFileMessages(array $issues): array
    {
        $scopes = [];
        foreach ($issues as $issue) {
            if (!$issue->hasFile() || $issue->symbolContext->className === null || !in_array($this->classifier->classifyIssue($issue), self::CROSS_FILE_KINDS, true)) {
                continue;
            }

            $scopes[($issue->ruleIdentifier ?? '_rule') . '|' . $issue->message][$issue->location->file . '|' . ($issue->scope?->id() ?? '')] = true;
        }

        return array_map(static fn (): bool => true, array_filter($scopes, static fn (array $places): bool => count($places) > 1));
    }
}
