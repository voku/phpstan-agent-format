<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;

final readonly class MarkdownAgentSerializer implements AgentSerializerInterface
{
    public function __construct(private LeanReport $leanReport = new LeanReport())
    {
    }

    public function serialize(PresentationResult $presentation): string
    {
        $root = $this->leanReport->build($presentation);

        $lines = [
            '# PHPStan Agent Repair Envelope',
            '',
            sprintf('- Total issues: %d', $presentation->totalIssues),
            sprintf('- Clusters: %d', count($root['clusters'])),
            sprintf('- Suppressed duplicates: %d', $root['summary']['suppressedDuplicates']),
        ];
        if (isset($root['nextStep'])) {
            $lines[] = sprintf('- %s', $root['nextStep']);
        }
        $lines[] = '';

        if (isset($root['repairGuide'])) {
            $lines[] = '## Repair guide';
            foreach ($root['repairGuide'] as $guide) {
                $lines[] = sprintf('- %s: %s %s', $guide['kind'], $guide['rootCauseSummary'], $guide['repairStrategySummary']);
            }
            $lines[] = '';
        }

        foreach ($root['clusters'] as $cluster) {
            $lines[] = sprintf('## [%s] %s', $cluster['kind'], $cluster['clusterId']);
            $lines[] = sprintf('- Rule: `%s`', $cluster['ruleIdentifier'] ?? 'n/a');
            if (isset($cluster['issueCount'])) {
                $lines[] = sprintf('- Issues: %d', $cluster['issueCount']);
            }
            if (isset($cluster['scope'])) {
                $lines[] = sprintf('- Scope: %s', $cluster['scope']);
            }
            if (isset($cluster['affectedFiles'])) {
                $lines[] = sprintf('- All locations: %s', implode(' ', $cluster['affectedFiles']));
            }

            foreach ($cluster['representativeIssues'] as $issue) {
                $lines[] = sprintf(
                    '  - %s%s%s%s',
                    match (true) {
                        isset($issue['location']) => '`' . $issue['location'] . '` ',
                        isset($issue['line']) => '`line ' . $issue['line'] . '` ',
                        default => '',
                    },
                    isset($issue['rule']) ? '(`' . $issue['rule'] . '`) ' : '',
                    $issue['message'],
                    isset($issue['fixable']) ? ' [fixable]' : '',
                );
                if (isset($issue['tip'])) {
                    $lines[] = '    - Tip: ' . $issue['tip'];
                }
                if (isset($issue['definition'])) {
                    $lines[] = '    - Definition: ' . $issue['definition'];
                }
                if (isset($issue['snippet'])) {
                    $lines = [...$lines, ...$this->codeBlock($issue['snippet']['startLine'], $issue['snippet']['lines'])];
                }
            }

            foreach ($cluster['additionalIssues'] ?? [] as $issue) {
                $lines[] = sprintf(
                    '  - `%s` %s%s',
                    isset($issue['line']) ? 'line ' . $issue['line'] : (string) ($issue['location'] ?? ''),
                    isset($issue['rule']) && $issue['rule'] !== ($cluster['ruleIdentifier'] ?? null) ? '(`' . $issue['rule'] . '`) ' : '',
                    $issue['message'],
                );
            }

            if (isset($cluster['additionalIssuesOmitted'])) {
                $lines[] = sprintf('  - … %d more messages, see all locations', $cluster['additionalIssuesOmitted']);
            }

            $lines[] = '';
        }

        if (isset($root['omittedFiles'])) {
            $lines[] = '## Not shown';
            foreach ($root['omittedFiles'] as $entry) {
                $lines[] = sprintf('- `%s`: %d issues', $entry['file'], $entry['issues']);
            }
            $lines[] = '';
        }

        if (isset($root['notices'])) {
            $lines[] = '## Architecture notices (advisory)';
            $lines[] = PresentationResult::NOTICES_ADVISORY;
            $lines[] = '';
            foreach ($root['notices'] as $notice) {
                $lines[] = sprintf('- `%s` %s: %s', $notice['subject'] ?? $notice['id'], $notice['title'], $notice['message']);
                foreach ($notice['refs'] as $ref) {
                    $lines[] = sprintf('  - ref: %s', $ref);
                }
            }
            $lines[] = '';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $code
     * @return list<string>
     */
    private function codeBlock(int $startLine, array $code): array
    {
        // Source code can contain fences itself, for example in heredocs or docblocks.
        $fence = '```';
        while (str_contains(implode("\n", $code), $fence)) {
            $fence .= '`';
        }

        $lines = ['    ' . $fence . 'php'];
        foreach ($code as $index => $line) {
            $lines[] = rtrim(sprintf('    %d: %s', $startLine + $index, $line));
        }
        $lines[] = '    ' . $fence;

        return $lines;
    }
}
