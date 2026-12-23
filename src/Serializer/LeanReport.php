<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Classification\IssueKind;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\CodeSnippet;
use Voku\PhpstanAgentFormat\Dto\EnclosingScope;
use Voku\PhpstanAgentFormat\Dto\IssueCluster;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Dto\RelatedDefinition;
use Voku\PhpstanAgentFormat\Support\ProjectPath;
use Voku\PhpstanAgentFormat\Support\Utf8;

/**
 * The report as a model should read it: nothing empty, nothing twice, paths relative to the working directory.
 *
 * JSON and NDJSON keep the complete schema for programs. TOON, markdown and compact text render this projection.
 *
 * @phpstan-type LeanIssue array{location?: string, line?: int, rule?: string, message: string, tip?: string, fixable?: true, definition?: string, docblock?: string, snippet?: array{startLine: int, lines: list<string>}}
 * @phpstan-type LeanCluster array{clusterId: string, kind: string, ruleIdentifier?: string, issueCount?: int, scope?: string, affectedFiles?: list<string>, representativeIssues: list<LeanIssue>, additionalIssues?: list<array<string, int|string>>, additionalIssuesOmitted?: int, suppressedDuplicateCount?: int}
 * @phpstan-type LeanRoot array{
 *     tool: string,
 *     phpstanVersion: string,
 *     summary: array{totalIssues: int, clusters: int, suppressedDuplicates: int, tokenStats: array{estimatedTokens: int, tokenBudget: int, wasReduced: bool}, omittedClusters?: int, omittedIssues?: int, omittedFiles?: int, incomplete?: true, fixableIssues?: int, fixableIgnoredIssues?: int},
 *     identifierDocs?: string,
 *     repairGuide?: list<array{kind: string, rootCauseSummary: string, repairStrategySummary: string}>,
 *     clusters: list<LeanCluster>,
 *     omittedFiles?: list<array{file: string, issues: int, rules: string}>,
 *     nextStep?: string,
 *     noticesAdvisory?: string,
 *     notices?: list<array{id: string, title: string, message: string, subject?: string, refs: list<string>}>
 * }
 */
final readonly class LeanReport
{
    private const MAX_AFFECTED_FILES = 25;
    private const MAX_LINE_LENGTH = 200;

    public function __construct(private ProjectPath $projectPath = new ProjectPath())
    {
    }

    /**
     * @return LeanRoot
     */
    public function build(PresentationResult $presentation): array
    {
        $full = $presentation->toArray();
        $clusters = array_map($this->cluster(...), $presentation->clusters);

        $summary = $full['summary'];
        $summary['suppressedDuplicates'] = array_sum(array_map(static fn (array $cluster): int => $cluster['suppressedDuplicateCount'] ?? 0, $clusters));

        $root = [
            'tool' => $full['tool'],
            'phpstanVersion' => $full['phpstanVersion'],
            'summary' => $summary,
        ];

        if (isset($full['identifierDocs'])) {
            $root['identifierDocs'] = $full['identifierDocs'];
        }

        $guide = $this->repairGuide($presentation->clusters);
        if ($guide !== []) {
            $root['repairGuide'] = $guide;
        }

        $root['clusters'] = $clusters;

        if (isset($full['omittedFiles'])) {
            $root['omittedFiles'] = array_map(
                fn (array $entry): array => [
                    'file' => $this->projectPath->relative($entry['file']),
                    'issues' => $entry['issues'],
                    'rules' => self::omittedRules($entry['rules'], $entry['issues']),
                ],
                $full['omittedFiles'],
            );
        }

        if (isset($full['nextStep'])) {
            $root['nextStep'] = $full['nextStep'];
        }

        if (isset($full['noticesAdvisory'], $full['notices'])) {
            $root['noticesAdvisory'] = $full['noticesAdvisory'];
            $root['notices'] = $full['notices'];
        }

        return $root;
    }

    /**
     * `argument.type:12,40 return.type(15):7,9 +3 more`. A rule has a count if not each of its issues has a line of its
     * own in the list. The end counts the issues of rules that are not listed.
     *
     * @param list<array{ruleIdentifier: ?string, issues: int, lines: list<int>}> $rules
     */
    private static function omittedRules(array $rules, int $issues): string
    {
        $parts = [];
        foreach ($rules as $rule) {
            $issues -= $rule['issues'];
            $count = $rule['issues'] !== count($rule['lines']) ? '(' . $rule['issues'] . ')' : '';
            $parts[] = ($rule['ruleIdentifier'] ?? 'n/a') . $count . ':' . implode(',', $rule['lines']);
        }

        if ($parts !== [] && $issues > 0) {
            $parts[] = sprintf('+%d more', $issues);
        }

        return implode(' ', $parts);
    }

    /**
     * Each hint once, instead of once per cluster and once per issue.
     *
     * @param list<IssueCluster> $clusters
     * @return list<array{kind: string, rootCauseSummary: string, repairStrategySummary: string}>
     */
    private function repairGuide(array $clusters): array
    {
        $guide = [];
        foreach ($clusters as $cluster) {
            if ($cluster->kind !== IssueKind::OTHER) {
                $guide[$cluster->kind] ??= [
                    'kind' => $cluster->kind,
                    'rootCauseSummary' => $cluster->rootCauseSummary,
                    'repairStrategySummary' => $cluster->repairStrategySummary,
                ];
            }
        }

        return array_values($guide);
    }

    /**
     * @return LeanCluster
     */
    private function cluster(IssueCluster $cluster): array
    {
        $shown = [];
        foreach ($cluster->representativeIssues as $issue) {
            $shown[$issue->ruleIdentifier . '|' . $issue->message] ??= $issue;
        }
        $shown = array_values($shown);
        $visible = [...$shown, ...$cluster->additionalIssues];

        $result = ['clusterId' => $cluster->clusterId, 'kind' => $cluster->kind];
        if ($cluster->ruleIdentifier !== null) {
            $result['ruleIdentifier'] = $cluster->ruleIdentifier;
        }
        if ($cluster->issueCount() > 1) {
            $result['issueCount'] = $cluster->issueCount();
        }

        $scope = $this->commonScope($cluster);
        if ($scope !== null) {
            $result['scope'] = sprintf('%s (lines %d-%d)', $scope->symbol, $scope->startLine, $scope->endLine);
        }

        $hidden = $cluster->issueCount() - count($visible) - $cluster->additionalIssuesOmitted;
        if ($cluster->issueCount() > count($visible) && $shown !== [] && $shown[0]->hasFile()) {
            $result['affectedFiles'] = $this->affectedFiles($cluster->affectedFiles);
        }

        $result['representativeIssues'] = $this->issues($shown, $cluster->ruleIdentifier);

        if ($cluster->additionalIssues !== []) {
            $result['additionalIssues'] = $this->additionalIssues($cluster);
        }

        if ($cluster->additionalIssuesOmitted > 0) {
            $result['additionalIssuesOmitted'] = $cluster->additionalIssuesOmitted;
        }

        if ($hidden > 0) {
            $result['suppressedDuplicateCount'] = $hidden;
        }

        return $result;
    }

    /**
     * Issues of one cluster are usually neighbours, so a path, tip, declaration or code line is only printed once.
     *
     * @param list<AgentIssue> $issues
     * @return list<LeanIssue>
     */
    private function issues(array $issues, ?string $clusterRule): array
    {
        $result = [];
        $known = [];
        $visibleLines = [];
        $previousFile = null;

        foreach ($issues as $issue) {
            $lean = $this->issue($issue, $clusterRule);
            $file = $issue->location->file;

            if (isset($lean['location']) && $file === $previousFile) {
                unset($lean['location']);
                $lean = ['line' => $issue->location->line] + $lean;
            }
            $previousFile = $file;

            foreach (['tip', 'definition', 'docblock'] as $key) {
                if (isset($lean[$key])) {
                    if (isset($known[$key][$lean[$key]])) {
                        unset($lean[$key]);
                        continue;
                    }
                    $known[$key][$lean[$key]] = true;
                }
            }

            if (isset($lean['snippet'])) {
                if (isset($visibleLines[$file][$issue->location->line])) {
                    unset($lean['snippet']);
                } else {
                    foreach (array_keys($lean['snippet']['lines']) as $offset) {
                        $visibleLines[$file][$lean['snippet']['startLine'] + $offset] = true;
                    }
                }
            }

            $result[] = $lean;
        }

        return $result;
    }

    /**
     * @return LeanIssue
     */
    private function issue(AgentIssue $issue, ?string $clusterRule): array
    {
        $result = [];
        if ($issue->hasFile()) {
            $result['location'] = $this->projectPath->relative($issue->location->file) . ':' . $issue->location->line;
        }
        if ($issue->ruleIdentifier !== null && $issue->ruleIdentifier !== $clusterRule) {
            $result['rule'] = $issue->ruleIdentifier;
        }
        $result['message'] = $issue->message;
        if ($issue->tip !== null) {
            $result['tip'] = $issue->tip;
        }
        if ($issue->fixable) {
            $result['fixable'] = true;
        }

        $lines = $this->codeLines($issue->snippet);
        $definition = $this->definition($issue, $lines);
        if ($definition !== null) {
            $result['definition'] = $definition;
        }
        if ($issue->docblock !== null) {
            $result['docblock'] = $issue->docblock;
        }

        if ($lines !== []) {
            $result['snippet'] = ['startLine' => $issue->snippet->startLine, 'lines' => $lines];
        }

        return $result;
    }

    /**
     * Rows with equal keys: TOON prints them as a table with a single header.
     *
     * @return list<array<string, int|string>>
     */
    private function additionalIssues(IssueCluster $cluster): array
    {
        $first = $cluster->representativeIssues[0] ?? null;
        $file = $first?->location->file;
        $sameFile = array_filter($cluster->additionalIssues, static fn (AgentIssue $issue): bool => $issue->location->file !== $file) === [];
        $sameRule = array_filter($cluster->additionalIssues, static fn (AgentIssue $issue): bool => $issue->ruleIdentifier !== $cluster->ruleIdentifier) === [];
        $knownTips = array_map(static fn (AgentIssue $issue): ?string => $issue->tip, $cluster->representativeIssues);

        $rows = [];
        foreach ($cluster->additionalIssues as $issue) {
            $row = $sameFile
                ? ['line' => $issue->location->line]
                : ['location' => $this->projectPath->relative($issue->location->file) . ':' . $issue->location->line];
            if (!$sameRule) {
                $row['rule'] = $issue->ruleIdentifier ?? '';
            }

            $message = $issue->message;
            if ($issue->tip !== null && !in_array($issue->tip, $knownTips, true)) {
                $message .= ' Tip: ' . $issue->tip;
            }
            if ($issue->fixable) {
                $message .= ' [fixable]';
            }
            $row['message'] = $message;
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Only declarations an agent cannot see yet: not the surrounding code and not what the snippet already shows.
     *
     * @param list<string> $lines the snippet as it is printed
     */
    private function definition(AgentIssue $issue, array $lines): ?string
    {
        $definition = $issue->relatedDefinition;
        if ($definition === null || $definition->relation !== RelatedDefinition::RELATION_TARGET) {
            return null;
        }

        $endLine = max($definition->line, $definition->endLine ?? $definition->line);
        if ($definition->file === $issue->location->file) {
            $surroundsIssue = $definition->line <= $issue->location->line && $issue->location->line <= $endLine;
            if ($surroundsIssue || $this->showsDefinition($lines, $issue->snippet->startLine, $definition)) {
                return null;
            }
        }

        return sprintf(
            '%s:%d%s %s',
            $this->projectPath->relative($definition->file),
            $definition->line,
            $endLine > $definition->line ? '-' . $endLine : '',
            $definition->snippet[0] ?? $definition->symbol,
        );
    }

    /**
     * Whether the printed lines contain the whole signature: they can end in the middle of it, and long ones are cut.
     *
     * @param list<string> $lines
     */
    private function showsDefinition(array $lines, int $startLine, RelatedDefinition $definition): bool
    {
        $offset = $definition->line - $startLine;
        if ($offset < 0 || $offset >= count($lines)) {
            return false;
        }

        $visible = $this->withoutLayout(implode('', array_slice($lines, $offset)));

        return str_contains($visible, $this->withoutLayout($definition->snippet[0] ?? ''));
    }

    private function withoutLayout(string $code): string
    {
        return preg_replace('/[\s,]+/', '', $code) ?? $code;
    }

    /**
     * The function around all issues of the cluster, also around the ones that are only listed by line.
     */
    private function commonScope(IssueCluster $cluster): ?EnclosingScope
    {
        $issue = $cluster->representativeIssues[0] ?? null;
        $scope = $issue?->scope;
        if ($issue === null || $scope === null) {
            return null;
        }

        foreach ($cluster->affectedFiles as $reference) {
            $position = (int) strrpos($reference, ':');
            $line = (int) substr($reference, $position + 1);
            if (substr($reference, 0, $position) !== $issue->location->file || $line < $scope->startLine || $line > $scope->endLine) {
                return null;
            }
        }

        return $scope;
    }

    /**
     * `src/A.php:12,40` instead of one entry per line.
     *
     * @param list<string> $references
     * @return list<string>
     */
    private function affectedFiles(array $references): array
    {
        $files = [];
        foreach ($references as $reference) {
            $position = (int) strrpos($reference, ':');
            $files[$this->projectPath->relative(substr($reference, 0, $position))][] = (int) substr($reference, $position + 1);
        }

        $result = [];
        foreach (array_slice($files, 0, self::MAX_AFFECTED_FILES, true) as $file => $lines) {
            sort($lines);
            $result[] = $file . ':' . implode(',', $lines);
        }

        if (count($files) > self::MAX_AFFECTED_FILES) {
            $result[] = sprintf('… and %d more files', count($files) - self::MAX_AFFECTED_FILES);
        }

        return $result;
    }

    /**
     * Source lines without their common indentation. Very long lines (data, minified code) are cut.
     *
     * @return list<string>
     */
    private function codeLines(CodeSnippet $snippet): array
    {
        $indentation = null;
        foreach ($snippet->lines as $line) {
            if (trim($line) !== '') {
                $length = strspn($line, " \t");
                $indentation = $indentation === null ? $length : min($indentation, $length);
            }
        }

        if ($indentation === null) {
            return [];
        }

        return array_map(static function (string $line) use ($indentation): string {
            $line = rtrim(substr($line, min($indentation, strspn($line, " \t"))));

            return Utf8::truncate($line, self::MAX_LINE_LENGTH);
        }, $snippet->lines);
    }
}
