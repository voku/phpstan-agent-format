<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Context;

use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\IssueCluster;

/**
 * Adds docblocks and declarations. This parses source files, so it only runs for issues that are part of the report.
 */
final readonly class IssueContextEnricher
{
    public function __construct(
        private AgentFormatConfig $config,
        private DocblockExtractor $docblockExtractor,
        private RelatedDefinitionExtractor $relatedDefinitionExtractor,
    ) {
    }

    public function enrich(IssueCluster $cluster): IssueCluster
    {
        if (!$this->config->includeDocblock && !$this->config->includeRelatedDefinition) {
            return $cluster;
        }

        return $cluster->withRepresentativeIssues(
            array_map($this->enrichIssue(...), $cluster->representativeIssues),
            $cluster->suppressedDuplicateCount,
        );
    }

    private function enrichIssue(AgentIssue $issue): AgentIssue
    {
        if (!$issue->hasFile()) {
            return $issue;
        }

        return $issue->withExtractedContext(
            $this->config->includeDocblock ? $this->docblockExtractor->extract($issue->location->file, $issue->location->line) : null,
            $this->config->includeRelatedDefinition ? $this->relatedDefinitionExtractor->extract($issue) : null,
        );
    }
}
