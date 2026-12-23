<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use InvalidArgumentException;
use JsonException;
use Voku\PhpstanAgentFormat\Ingestion\ImportedPhpstanError;
use Voku\PhpstanAgentFormat\Ingestion\PhpstanJsonExportIngestor;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class PhpstanJsonExportIngestorTest
{
    public static function run(): void
    {
        $payload = [
            'files' => [
                '/tmp/a.php' => [
                    'messages' => [
                        [
                            'message' => 'Problem A',
                            'line' => 0,
                            'identifier' => '',
                            'tip' => '',
                            'metadata' => [
                                'shape' => ['foo' => 'bar'],
                                'list' => [
                                    ['key' => 'value'],
                                    'leaf',
                                ],
                            ],
                            'nodeLine' => 7,
                            'nodeType' => 'Expr',
                            'traitFilePath' => '/tmp/trait.php',
                        ],
                        [
                            'message' => '',
                            'line' => 99,
                        ],
                        'skip-me',
                    ],
                ],
                '/tmp/b.php' => [
                    'messages' => 'invalid',
                ],
                'invalid-file-key' => 'invalid-entry',
            ],
            'errors' => [
                'Top level error',
                '',
                ['skip-me'],
            ],
        ];

        $ingestor = new PhpstanJsonExportIngestor();
        $decodedFromArray = $ingestor->ingest($payload);
        $decodedFromString = $ingestor->ingest(json_encode($payload, JSON_THROW_ON_ERROR));

        TestCase::assertSame(1, count($decodedFromArray['fileSpecificErrors']), 'Only valid file-specific errors should be imported from array payloads.');
        TestCase::assertSame(['Top level error'], $decodedFromArray['notFileSpecificErrors'], 'Only non-empty top-level string errors should be imported.');
        TestCase::assertSame(1, count($decodedFromString['fileSpecificErrors']), 'String payloads should decode to the same valid file-specific errors.');
        TestCase::assertSame(['Top level error'], $decodedFromString['notFileSpecificErrors'], 'String payloads should decode to the same top-level errors.');

        $noisyPayload = "PHPStan advisory preamble with {not-json} braces\n" . json_encode($payload, JSON_THROW_ON_ERROR);
        $decodedFromNoisyString = $ingestor->ingest($noisyPayload);
        TestCase::assertSame(1, count($decodedFromNoisyString['fileSpecificErrors']), 'Noisy string payloads should decode from the first JSON object line.');
        TestCase::assertSame(['Top level error'], $decodedFromNoisyString['notFileSpecificErrors'], 'Noisy string payloads should preserve top-level errors.');

        /** @var ImportedPhpstanError $error */
        $error = $decodedFromArray['fileSpecificErrors'][0];
        TestCase::assertSame('/tmp/a.php', $error->getFile(), 'Imported PHPStan errors should preserve file paths.');
        TestCase::assertSame(1, $error->getLine(), 'Imported PHPStan errors should normalize line numbers to be at least one.');
        TestCase::assertSame(null, $error->getIdentifier(), 'Empty identifiers should normalize to null.');
        TestCase::assertSame(null, $error->getTip(), 'Empty tips should normalize to null.');
        TestCase::assertSame(7, $error->getNodeLine(), 'Node lines should be preserved when present.');
        TestCase::assertSame('Expr', $error->getNodeType(), 'Node types should be preserved when present.');
        TestCase::assertSame('/tmp/trait.php', $error->getTraitFilePath(), 'Trait file paths should be preserved when present.');
        TestCase::assertSame(
            [
                'shape' => ['foo' => 'bar'],
                'list' => [
                    ['key' => 'value'],
                    'leaf',
                ],
            ],
            $error->getMetadata(),
            'Metadata should remain normalized without dropping maps or indexed entries.',
        );

        $exceptions = $ingestor->ingest(['files' => ['/tmp/a.php' => ['messages' => [
            ['message' => 'Syntax error', 'line' => 1, 'identifier' => 'phpstan.parse', 'ignorable' => false],
            ['message' => 'Non-ignorable rule error', 'line' => 1, 'identifier' => 'nullsafe.assign', 'ignorable' => false],
            ['message' => 'Rule error', 'line' => 1, 'identifier' => 'return.type', 'ignorable' => true],
            ['message' => 'Unknown', 'line' => 1, 'identifier' => 'phpstan.parse'],
        ]]]])['fileSpecificErrors'];
        TestCase::assertSame(
            [true, false, false, false],
            array_map(static fn (ImportedPhpstanError $error): bool => $error->hasNonIgnorableException(), $exceptions),
            'Only non-ignorable parse, reflection and internal errors stand for an exception.',
        );
        TestCase::assertSame(
            [false, false, true, true],
            array_map(static fn (ImportedPhpstanError $error): bool => $error->canBeIgnored(), $exceptions),
            'Errors are ignorable unless the export denies it.',
        );

        self::assertTextAfterTheJsonIsSkipped($ingestor);
        self::assertOnlyACleanExportHasNoErrors($ingestor);

        $threw = false;
        try {
            $ingestor->ingest('123');
        } catch (InvalidArgumentException) {
            $threw = true;
        }

        TestCase::assertTrue($threw, 'Scalar JSON payloads should be rejected because PHPStan exports must decode to object-like arrays.');
    }

    private static function assertTextAfterTheJsonIsSkipped(PhpstanJsonExportIngestor $ingestor): void
    {
        $text = 'Offset \'}"\\\' does not exist on array{}|array{a: 1}. {"totals":{"errors":0}}';
        $json = json_encode(['totals' => ['errors' => 0, 'file_errors' => 1], 'files' => ['/tmp/a.php' => ['messages' => [['message' => $text, 'line' => 1]]]], 'errors' => []], JSON_THROW_ON_ERROR);
        $trailers = [
            "Elapsed time: 1.11 seconds\nPeak memory: 74 MB\n",
            "PHP Warning:  failed loading /tmp/{project}/extension.php\n",
            "\n{\"other\": {}}\n",
            "\n ! [WARNING] Result is incomplete because of severe errors.\n\n   Fix these errors first and then re-run PHPStan to get all reported errors.\n",
        ];
        foreach ($trailers as $trailer) {
            $errors = $ingestor->ingest("Note: Using configuration file phpstan.neon.\n" . $json . $trailer)['fileSpecificErrors'];
            TestCase::assertSame([$text], array_map(static fn (ImportedPhpstanError $error): string => $error->getMessage(), $errors), 'PHPStan output on stderr after the JSON should be skipped.');
        }

        foreach ([substr($json, 0, -20), substr($json, 0, -1), '{"files"', 'PHPStan crashed.'] as $broken) {
            $message = null;
            try {
                $ingestor->ingest($broken);
            } catch (JsonException $exception) {
                $message = $exception->getMessage();
            }
            json_decode($broken);
            TestCase::assertSame(json_last_error_msg(), $message, 'Truncated JSON should still be rejected: ' . $broken);
        }
    }

    private static function assertOnlyACleanExportHasNoErrors(PhpstanJsonExportIngestor $ingestor): void
    {
        $none = ['fileSpecificErrors' => [], 'notFileSpecificErrors' => []];
        foreach ([
            '{"totals":{"errors":0,"file_errors":0},"files":{},"errors":[]}',
            '{"totals":{"errors":0,"file_errors":0},"files":[],"errors":[]}',
            '{"files":[],"errors":[]}',
        ] as $clean) {
            TestCase::assertSame($none, $ingestor->ingest($clean), 'A clean run has no errors: ' . $clean);
        }

        foreach ([
            '{}',
            '[]',
            '{"files":{}}',
            '{"errors":[]}',
            '{"message":"Not Found"}',
            '{"files":null,"errors":null}',
            '{"totals":{"errors":0,"file_errors":3},"files":{},"errors":[]}',
            '{"totals":{"errors":1,"file_errors":0},"files":{},"errors":[]}',
            '{"totals":{"errors":0,"file_errors":"3"},"files":{},"errors":[]}',
            '{"totals":5,"files":{},"errors":[]}',
            '{"files":{"/tmp/a.php":{"errors":1,"messages":[]}},"errors":[]}',
            '{"files":{"/tmp/a.php":{"errors":1,"messages":[{"message":"","line":1}]}},"errors":[]}',
            '{"files":{},"errors":[{"message":"Not a string"}]}',
        ] as $unknown) {
            foreach ([$unknown, json_decode($unknown, true)] as $payload) {
                $rejected = false;
                try {
                    $ingestor->ingest($payload);
                } catch (InvalidArgumentException) {
                    $rejected = true;
                }
                TestCase::assertTrue($rejected, 'This does not say that the run was clean: ' . $unknown);
            }
        }

        $clean = '{"totals":{"errors":0,"file_errors":0},"files":{},"errors":[]}';
        $failed = '{"totals":{"errors":1,"file_errors":0},"files":{},"errors":["Problem"]}';
        foreach ([
            '',
            "\n",
            "Invalid configuration:\nUnexpected item 'parameters › nope'.\n",
            $clean . $failed,
            $clean . "\n" . json_encode(json_decode($failed), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
            $failed . "\n" . $clean,
            $failed . "\n" . $failed,
            $clean . "\n> phpstan analyse -c {b}.neon\n" . $failed,
            'src: ' . $failed . "\n" . $clean,
            "[\n" . $clean . ",\n" . $failed . "\n]",
            $clean . "\n" . '{"errors":["Problem"],"files":{},"totals":{"errors":1,"file_errors":0}}',
        ] as $noExport) {
            $rejected = false;
            try {
                $ingestor->ingest($noExport);
            } catch (JsonException|InvalidArgumentException) {
                $rejected = true;
            }
            TestCase::assertTrue($rejected, 'This is not one PHPStan export: ' . $noExport);
        }
    }
}
