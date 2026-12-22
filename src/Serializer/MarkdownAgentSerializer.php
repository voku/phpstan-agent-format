<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;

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
        if (isset($root['summary']['omittedClusters'], $root['summary']['omittedIssues'])) {
            $lines[] = sprintf('- Omitted by `maxClusters`: %d clusters with %d issues', $root['summary']['omittedClusters'], $root['summary']['omittedIssues']);
        }
        if (isset($root['summary']['incomplete'])) {
            $lines[] = '- Incomplete: PHPStan left out all other errors; fix the reported ones first, then re-run';
        }
        if (isset($root['summary']['fixableIssues'])) {
            $lines[] = sprintf('- Auto-fixable: %d (`phpstan analyse --fix`)', $root['summary']['fixableIssues']);
        }
        if (isset($root['summary']['fixableIgnoredIssues'])) {
            $lines[] = sprintf('- Auto-fixable, but ignored: %d (`phpstan analyse --fix-ignored`)', $root['summary']['fixableIgnoredIssues']);
        }
        if (isset($root['identifierDocs'])) {
            $lines[] = sprintf('- Rule documentation: `%s`', $root['identifierDocs']);
        }
        $lines[] = '';

        foreach ($root['clusters'] as $cluster) {
            $lines[] = sprintf('## [%s] %s', $cluster['kind'], $cluster['clusterId']);
            $lines[] = sprintf('- Rule: `%s`', $cluster['ruleIdentifier'] ?? 'n/a');
            $lines[] = sprintf('- Root cause: %s', $cluster['rootCauseSummary']);
            $lines[] = sprintf('- Repair strategy: %s', $cluster['repairStrategySummary']);
            $lines[] = sprintf('- Suppressed duplicates: %d', $cluster['suppressedDuplicateCount']);
            if (isset($cluster['fixableCount'])) {
                $lines[] = sprintf('- Auto-fixable: %d', $cluster['fixableCount']);
            }

            foreach ($cluster['representativeIssues'] as $issue) {
                $lines[] = sprintf('  - `%s:%d` %s', $issue['location']['file'], $issue['location']['line'], $issue['message']);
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
}
