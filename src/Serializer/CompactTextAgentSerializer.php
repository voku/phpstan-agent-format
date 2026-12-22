<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;

final class CompactTextAgentSerializer implements AgentSerializerInterface
{
    public function serialize(PresentationResult $presentation): string
    {
        $root = $presentation->toArray();
        $summary = sprintf(
            'phpstan-agent-format totalIssues=%d clusters=%d suppressed=%d',
            $root['summary']['totalIssues'],
            $root['summary']['clusters'],
            $root['summary']['suppressedDuplicates']
        );
        if (isset($root['summary']['omittedClusters'], $root['summary']['omittedIssues'])) {
            $summary .= sprintf(' omittedClusters=%d omittedIssues=%d', $root['summary']['omittedClusters'], $root['summary']['omittedIssues']);
        }
        if (isset($root['summary']['incomplete'])) {
            $summary .= ' incomplete=true';
        }
        if (isset($root['summary']['fixableIssues'])) {
            $summary .= sprintf(' fixable=%d', $root['summary']['fixableIssues']);
        }
        if (isset($root['summary']['fixableIgnoredIssues'])) {
            $summary .= sprintf(' fixableIgnored=%d', $root['summary']['fixableIgnoredIssues']);
        }
        if (isset($root['identifierDocs'])) {
            $summary .= ' identifierDocs=' . $root['identifierDocs'];
        }
        $lines = [$summary];

        foreach ($root['clusters'] as $cluster) {
            $line = sprintf(
                '[%s] rule=%s cause="%s" fix="%s" dup=%d',
                $cluster['clusterId'],
                $cluster['ruleIdentifier'] ?? 'n/a',
                $cluster['rootCauseSummary'],
                $cluster['repairStrategySummary'],
                $cluster['suppressedDuplicateCount']
            );
            if ($cluster['affectedFiles'] !== []) {
                $line .= ' at=' . $cluster['affectedFiles'][0];
            }
            if (isset($cluster['fixableCount'])) {
                $line .= sprintf(' fixable=%d', $cluster['fixableCount']);
            }
            $lines[] = $line;
        }

        foreach ($root['notices'] ?? [] as $notice) {
            $subject = isset($notice['subject']) ? sprintf(' subject=%s', $notice['subject']) : '';
            $line = sprintf('notice[%s] advisory%s title="%s" msg="%s"', $notice['id'], $subject, $notice['title'], $notice['message']);
            if ($notice['refs'] !== []) {
                $line .= ' refs=' . json_encode($notice['refs'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
            $lines[] = $line;
        }

        return implode("\n", $lines) . "\n";
    }
}
