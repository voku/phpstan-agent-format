<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$tests = [
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\DtoTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\ClustererTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\IssueNormalizerTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\IssueClassificationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\EnclosingScopeLocatorTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\LeanReportTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\ReportRobustnessTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\TokenBudgetReducerTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\PhpSymbolScannerTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\RedactorTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\AgentErrorFormatterTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\ArchitectureNoticeBuilderTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\PhpstanJsonExportIngestorTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\PhpstanFixabilityTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\PhpstanTipHintsTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Unit\\SerializerTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\FormatterIntegrationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliBlindSpotMatrixTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliConfigIntegrationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliItpContextTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliIntegrationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliFixtureMatrixTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliRepairContextTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanJsonExportIntegrationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliFixabilityIntegrationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliIgnoreErrorsIntegrationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanCliIncompleteResultIntegrationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanReportParityIntegrationTest', 'run'],
    ['Voku\\PhpstanAgentFormat\\Tests\\Integration\\PhpstanReducedReportParityIntegrationTest', 'run'],
];

$failures = [];

foreach ($tests as [$className, $method]) {
    $testLabel = $className . '::' . $method;

    try {
        if (!class_exists($className) || !method_exists($className, $method)) {
            throw new RuntimeException(sprintf('Invalid test callable: %s', $testLabel));
        }

        call_user_func([$className, $method]);
        echo "[PASS] {$testLabel}\n";
    } catch (Throwable $throwable) {
        $failures[] = "[FAIL] {$testLabel}: " . $throwable->getMessage();
    }
}

if ($failures !== []) {
    echo implode("\n", $failures) . "\n";
    exit(1);
}

echo "All tests passed.\n";
