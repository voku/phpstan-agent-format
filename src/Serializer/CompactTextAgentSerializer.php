<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Support\SingleLine;

final class CompactTextAgentSerializer implements AgentSerializerInterface
{
    public function serialize(PresentationResult $presentation): string
    {
        $root = $presentation->toArray();
        $lines = [
            sprintf(
                'phpstan-agent-format totalIssues=%d clusters=%d suppressed=%d',
                $root['summary']['totalIssues'],
                $root['summary']['clusters'],
                $root['summary']['suppressedDuplicates']
            ),
        ];

        if (isset($root['summary']['suppressedClusters'], $root['summary']['suppressedClusterIssues'])) {
            $lines[0] .= sprintf(
                ' suppressedClusters=%d suppressedClusterIssues=%d',
                $root['summary']['suppressedClusters'],
                $root['summary']['suppressedClusterIssues']
            );
        }

        foreach ($root['clusters'] as $cluster) {
            $lines[] = sprintf(
                '[%s] rule=%s cause=%s fix=%s dup=%d',
                $cluster['clusterId'],
                self::word($cluster['ruleIdentifier'] ?? 'n/a'),
                SingleLine::quote($cluster['rootCauseSummary']),
                SingleLine::quote($cluster['repairStrategySummary']),
                $cluster['suppressedDuplicateCount']
            );
        }

        foreach ($root['notices'] ?? [] as $notice) {
            $subject = isset($notice['subject']) ? sprintf(' subject=%s', self::word($notice['subject'])) : '';
            $line = sprintf('notice[%s] advisory%s title=%s msg=%s', self::word($notice['id']), $subject, SingleLine::quote($notice['title']), SingleLine::quote($notice['message']));
            if ($notice['refs'] !== []) {
                $line .= ' refs=' . json_encode($notice['refs'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
            $lines[] = $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * For values without quotes around them: rule identifiers and notice ids. Backslashes of class names stay as they are.
     */
    private static function word(string $text): string
    {
        return str_replace('"', '\"', SingleLine::flatten($text));
    }
}
