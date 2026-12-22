<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Formatter;

use Composer\InstalledVersions;
use PHPStan\Command\AnalysisResult;
use Voku\PhpstanAgentFormat\Budget\TokenBudgetReducer;
use Voku\PhpstanAgentFormat\Cluster\IssueClusterer;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Context\IssueContextEnricher;
use Voku\PhpstanAgentFormat\Dto\Notice;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Dto\TokenStats;
use Voku\PhpstanAgentFormat\Ingestion\PhpstanJsonExportIngestor;
use Voku\PhpstanAgentFormat\Normalizer\IssueNormalizer;

final readonly class AgentPresentationBuilder
{
    public const TOOL_NAME = 'phpstan-agent-format';
    private const UNKNOWN_VERSION = 'unknown';

    public function __construct(
        private AgentFormatConfig $config,
        private IssueNormalizer $issueNormalizer,
        private IssueClusterer $issueClusterer,
        private TokenBudgetReducer $tokenBudgetReducer,
        private IssueContextEnricher $contextEnricher,
    ) {
    }

    /**
     * @param list<Notice> $notices
     */
    public function buildFromAnalysisResult(AnalysisResult $analysisResult, array $notices = []): PresentationResult
    {
        return $this->buildFromNormalizedIssues($this->issueNormalizer->normalize($analysisResult), $notices);
    }

    /**
     * @param array<string, mixed>|string $payload
     * @param list<Notice> $notices
     */
    public function buildFromPhpstanJsonExport(array|string $payload, array $notices = []): PresentationResult
    {
        $ingested = (new PhpstanJsonExportIngestor())->ingest($payload);

        return $this->buildFromNormalizedIssues(
            $this->issueNormalizer->normalizeRaw(
                $ingested['fileSpecificErrors'],
                $ingested['notFileSpecificErrors'],
            ),
            $notices,
        );
    }

    /**
     * @param list<\Voku\PhpstanAgentFormat\Dto\AgentIssue> $issues
     * @param list<Notice> $notices
     */
    private function buildFromNormalizedIssues(array $issues, array $notices): PresentationResult
    {
        $allClusters = $this->issueClusterer->cluster($issues);
        $clusters = array_map($this->contextEnricher->enrich(...), array_slice($allClusters, 0, $this->config->maxClusters));

        $suppressedDuplicates = 0;
        foreach ($clusters as $cluster) {
            $suppressedDuplicates += $cluster->suppressedDuplicateCount;
        }

        $presentation = new PresentationResult(
            tool: self::TOOL_NAME,
            phpstanVersion: $this->phpstanVersion(),
            totalIssues: count($issues),
            suppressedDuplicates: $suppressedDuplicates,
            clusters: $clusters,
            tokenStats: new TokenStats(0, $this->config->tokenBudget, false),
            notices: $notices,
            omittedClusters: array_slice($allClusters, $this->config->maxClusters),
        );

        return $this->tokenBudgetReducer->reduce($presentation);
    }

    private function phpstanVersion(): string
    {
        // Not getPrettyVersion(): inside PHPStan it answers for the PHAR, which has no version, before the project.
        foreach (InstalledVersions::getAllRawData() as $installed) {
            $version = $installed['versions']['phpstan/phpstan']['pretty_version'] ?? null;
            if ($version !== null) {
                return $version;
            }
        }

        return self::UNKNOWN_VERSION;
    }
}
