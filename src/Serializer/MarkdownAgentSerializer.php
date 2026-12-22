<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Support\SingleLine;

final class MarkdownAgentSerializer implements AgentSerializerInterface
{
    public function serialize(PresentationResult $presentation): string
    {
        $root = $presentation->toArray();

        $lines = [
            '# PHPStan Agent Repair Envelope',
            '',
            sprintf('- Total issues: %d', $root['summary']['totalIssues']),
            sprintf('- Clusters: %d', $root['summary']['clusters']),
            sprintf('- Suppressed duplicates: %d', $root['summary']['suppressedDuplicates']),
        ];
        if (isset($root['summary']['suppressedClusters'], $root['summary']['suppressedClusterIssues'])) {
            $lines[] = sprintf('- Suppressed clusters: %d (%d issues, see maxClusters)', $root['summary']['suppressedClusters'], $root['summary']['suppressedClusterIssues']);
        }
        $lines[] = '';

        foreach ($root['clusters'] as $cluster) {
            $lines[] = sprintf('## [%s] %s', $cluster['kind'], $cluster['clusterId']);
            $lines[] = sprintf('- Rule: %s', self::code($cluster['ruleIdentifier'] ?? 'n/a'));
            $lines[] = sprintf('- Root cause: %s', $cluster['rootCauseSummary']);
            $lines[] = sprintf('- Repair strategy: %s', $cluster['repairStrategySummary']);
            $lines[] = sprintf('- Suppressed duplicates: %d', $cluster['suppressedDuplicateCount']);

            foreach ($cluster['representativeIssues'] as $issue) {
                $lines[] = sprintf('  - %s %s', self::code($issue['location']['file'] . ':' . $issue['location']['line']), $issue['message']);
            }

            $lines[] = '';
        }

        if (isset($root['notices'])) {
            $lines[] = '## Architecture notices (advisory)';
            $lines[] = PresentationResult::NOTICES_ADVISORY;
            $lines[] = '';
            foreach ($root['notices'] as $notice) {
                $lines[] = sprintf('- %s %s: %s', self::code($notice['subject'] ?? $notice['id']), $notice['title'], $notice['message']);
                foreach ($notice['refs'] as $ref) {
                    $lines[] = sprintf('  - ref: %s', $ref);
                }
            }
            $lines[] = '';
        }

        // Every entry is one line. A line break inside a text from outside would start a heading or a list item of its own.
        return implode("\n", array_map(SingleLine::flatten(...), $lines)) . "\n";
    }

    private static function code(string $text): string
    {
        // A backtick would end the code span, so the fence has to be longer than any run of backticks in the text.
        preg_match_all('/`++/', $text, $runs);
        $fence = str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
        $padding = $fence === '`' ? '' : ' ';

        return $fence . $padding . $text . $padding . $fence;
    }
}
