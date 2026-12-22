<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Integration;

use HelgeSverre\Toon\Toon;
use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

/**
 * The report for a small project with real relations between its files, as an agent gets it from the CLI.
 *
 * @phpstan-type Issue array{message: string, line?: int, location?: string, definition?: string, snippet?: array{startLine: int, lines: list<string>}}
 * @phpstan-type Cluster array{kind: string, ruleIdentifier: string, issueCount?: int, scope?: string, affectedFiles?: list<string>, representativeIssues: non-empty-list<Issue>, additionalIssues?: list<Issue>, suppressedDuplicateCount?: int}
 */
final class PhpstanCliRepairContextTest
{
    public static function run(): void
    {
        $root = dirname(__DIR__, 2);
        $config = $root . '/tests/Config/phpstan-agent-shop.neon';

        [$toon, $exitCode] = TestCase::runPhpstan($root, $config, 'agent');
        TestCase::assertSame(1, $exitCode, 'The shop fixture should have issues.');
        $toonFromExport = self::fromJsonExport($root, $config);

        // The JSON export has no PHPStan reflection, but an agent must not get a different report because of that.
        foreach (['CLI' => $toon, 'JSON export' => $toonFromExport] as $source => $report) {
            // Paths are relative to the working directory of the run.
            $report = str_replace($root . '/', '', $report);
            /** @var array{phpstanVersion: string, summary: array{totalIssues: int}, clusters: list<Cluster>} $decoded */
            $decoded = Toon::decode($report);

            TestCase::assertTrue(preg_match('/^\d+\.\d+\.\d+/', $decoded['phpstanVersion']) === 1, $source . ' should report the real PHPStan version, got ' . $decoded['phpstanVersion']);
            self::assertEveryIssueIsAccountedFor($source, $decoded);
            self::assertUnknownClassComesFirst($source, $decoded['clusters'][0]);
            self::assertCallSitesShareOneCluster($source, $decoded['clusters']);
            self::assertUndefinedMethodExplainsMixed($source, $decoded['clusters']);
            self::assertTraitErrorsPointToTheTrait($source, $decoded['clusters']);
            self::assertDefinitionsNameTheRealDeclaration($source, $decoded['clusters']);
        }
    }

    private static function fromJsonExport(string $root, string $config): string
    {
        [$json] = TestCase::runPhpstan($root, $config, 'json');

        return (new AgentErrorFormatter())->formatPhpstanJsonExport($json);
    }

    /**
     * @param array{summary: array{totalIssues: int}, clusters: list<Cluster>} $report
     */
    private static function assertEveryIssueIsAccountedFor(string $source, array $report): void
    {
        $issues = array_sum(array_map(static fn (array $cluster): int => $cluster['issueCount'] ?? 1, $report['clusters']));

        TestCase::assertSame(17, $report['summary']['totalIssues'], $source . ' should count all issues.');
        TestCase::assertSame(17, $issues, $source . ' should assign every issue to a cluster.');
    }

    /**
     * @param Cluster $cluster
     */
    private static function assertUnknownClassComesFirst(string $source, array $cluster): void
    {
        TestCase::assertSame(['unknown-class', 2], [$cluster['kind'], $cluster['issueCount'] ?? 1], $source . ' should start with the missing class and all of its users.');
        TestCase::assertTrue(str_starts_with($cluster['scope'] ?? '', 'Order::export (lines '), $source . ' should name the function to edit.');
    }

    /**
     * @param list<Cluster> $clusters
     */
    private static function assertCallSitesShareOneCluster(string $source, array $clusters): void
    {
        $cluster = self::clusterWith($clusters, 'Mailer::send() expects non-empty-string, non-empty-string|null given.');

        TestCase::assertSame('nullable-propagation', $cluster['kind'], $source . ' should recognise the nullable argument.');
        TestCase::assertSame(['tests/Fixture/Shop/InvoiceService.php:17', 'tests/Fixture/Shop/ReminderService.php:15'], $cluster['affectedFiles'] ?? [], $source . ' should list the call sites of both files.');
        TestCase::assertSame(null, $cluster['scope'] ?? null, $source . ' must not name one function for a cluster that spans files.');
        TestCase::assertSame(
            'tests/Fixture/Shop/Mailer.php:12-15 public function send(string $recipient, string $body): void',
            $cluster['representativeIssues'][0]['definition'] ?? null,
            $source . ' should show the called method, which is declared in another file.',
        );
    }

    /**
     * @param list<Cluster> $clusters
     */
    private static function assertUndefinedMethodExplainsMixed(string $source, array $clusters): void
    {
        $cluster = self::clusterWith($clusters, 'Customer::shippingAddress().');

        TestCase::assertSame('method.notFound', $cluster['ruleIdentifier'], $source . ' should name the cluster after the cause.');
        TestCase::assertTrue(
            str_contains($cluster['representativeIssues'][1]['message'] ?? '', 'should return string but returns mixed.'),
            $source . ' should show the follow-up error next to its cause.',
        );
        TestCase::assertTrue(
            str_starts_with($cluster['representativeIssues'][0]['definition'] ?? '', 'tests/Fixture/Shop/Customer.php:7'),
            $source . ' should point to the class that lacks the method.',
        );
    }

    /**
     * @param list<Cluster> $clusters
     */
    private static function assertTraitErrorsPointToTheTrait(string $source, array $clusters): void
    {
        $issue = self::clusterWith($clusters, 'Cart::formatPrice() should return string')['representativeIssues'][0];

        TestCase::assertSame('tests/Fixture/Shop/FormatsPrice.php:11', $issue['location'] ?? null, $source . ' should report the trait file, not the class that uses the trait.');
        TestCase::assertTrue(str_contains(implode("\n", $issue['snippet']['lines'] ?? []), 'return $cents / 100;'), $source . ' should show the code of the trait.');
    }

    /**
     * Queue\Mailer::send() wraps a class and method with the same names and calls a method that comes from a trait.
     *
     * @param list<Cluster> $clusters
     */
    private static function assertDefinitionsNameTheRealDeclaration(string $source, array $clusters): void
    {
        $definitions = [];
        foreach (self::clusterWith($clusters, 'Cart::formatPrice() expects int, string given.')['representativeIssues'] as $issue) {
            $definitions[] = $issue['definition'] ?? null;
        }

        TestCase::assertSame([
            'tests/Fixture/Shop/FormatsPrice.php:9-12 public function formatPrice(int $cents): string',
            'tests/Fixture/Shop/Mailer.php:12-15 public function send(string $recipient, string $body): void',
        ], $definitions, $source . ' should show the trait that declares the method, and the wrapped class instead of the wrapper.');
    }

    /**
     * @param list<Cluster> $clusters
     * @return Cluster
     */
    private static function clusterWith(array $clusters, string $message): array
    {
        foreach ($clusters as $cluster) {
            foreach ($cluster['representativeIssues'] as $issue) {
                if (str_contains($issue['message'], $message)) {
                    return $cluster;
                }
            }
        }

        throw new \RuntimeException('No cluster shows: ' . $message);
    }
}
