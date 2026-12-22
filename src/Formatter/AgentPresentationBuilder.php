<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Formatter;

use Composer\InstalledVersions;
use PHPStan\Command\AnalysisResult;
use Voku\PhpstanAgentFormat\Budget\TokenBudgetReducer;
use Voku\PhpstanAgentFormat\Cluster\IssueClusterer;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\Notice;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Dto\TokenStats;
use Voku\PhpstanAgentFormat\Ingestion\PhpstanJsonExportIngestor;
use Voku\PhpstanAgentFormat\Normalizer\IssueNormalizer;
use Voku\PhpstanAgentFormat\Support\OptionalGetter;

final readonly class AgentPresentationBuilder
{
    public const TOOL_NAME = 'phpstan-agent-format';

    public function __construct(
        private AgentFormatConfig $config,
        private IssueNormalizer $issueNormalizer,
        private IssueClusterer $issueClusterer,
        private TokenBudgetReducer $tokenBudgetReducer,
    ) {
    }

    /**
     * @param list<Notice> $notices
     */
    public function buildFromAnalysisResult(AnalysisResult $analysisResult, array $notices = []): PresentationResult
    {
        // Exists since PHPStan 2.3.5.
        $fixableIgnoredErrors = OptionalGetter::call($analysisResult, 'getFixableIgnoredErrors');

        return $this->buildFromNormalizedIssues(
            $this->issueNormalizer->normalize($analysisResult),
            $notices,
            $this->issueNormalizer->isIncomplete($analysisResult->getFileSpecificErrors(), $analysisResult->getNotFileSpecificErrors()),
            is_array($fixableIgnoredErrors) ? count($fixableIgnoredErrors) : 0,
        );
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
            $this->issueNormalizer->isIncomplete($ingested['fileSpecificErrors'], $ingested['notFileSpecificErrors']),
        );
    }

    /**
     * @param list<AgentIssue> $issues
     * @param list<Notice> $notices
     */
    private function buildFromNormalizedIssues(array $issues, array $notices, bool $incomplete, int $fixableIgnoredIssues = 0): PresentationResult
    {
        $allClusters = $this->issueClusterer->clusterAll($issues);
        $clusters = array_slice($allClusters, 0, $this->config->maxClusters);
        $omittedClusters = array_slice($allClusters, $this->config->maxClusters);

        $omittedIssues = 0;
        foreach ($omittedClusters as $cluster) {
            $omittedIssues += count($cluster->representativeIssues) + $cluster->suppressedDuplicateCount;
        }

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
            omittedClusters: count($omittedClusters),
            omittedIssues: $omittedIssues,
            incomplete: $incomplete,
            fixableIssues: count(array_filter($issues, static fn (AgentIssue $issue): bool => $issue->fixable)),
            fixableIgnoredIssues: $fixableIgnoredIssues,
        );

        return $this->tokenBudgetReducer->reduce($presentation);
    }

    private function phpstanVersion(): string
    {
        if (!class_exists(InstalledVersions::class)) {
            return 'unknown';
        }

        // The phar has its own dataset with phpstan/phpstan-src as the root, which is the version that runs, and with
        // phpstan/phpstan only as a replaced package without a version. Hence InstalledVersions::getPrettyVersion() is null there.
        foreach (['phpstan/phpstan-src', 'phpstan/phpstan'] as $package) {
            foreach (InstalledVersions::getAllRawData() as $installed) {
                $version = $installed['versions'][$package]['pretty_version'] ?? '';
                if ($version !== '') {
                    return $version;
                }
            }
        }

        return 'unknown';
    }
}
