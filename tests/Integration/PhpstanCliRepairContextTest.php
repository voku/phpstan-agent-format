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
 * @phpstan-type Report array{phpstanVersion: string, summary: array{totalIssues: int}, clusters: list<Cluster>, files?: array<string, list<array{lines: int|string, rule: string, message: string}>>, declarations?: list<array{location: string, code: string}>}
 */
final class PhpstanCliRepairContextTest
{
    public static function run(): void
    {
        foreach (self::reports([]) as $source => $report) {
            TestCase::assertTrue(preg_match('/^\d+\.\d+\.\d+/', $report['phpstanVersion']) === 1, $source . ' should report the real PHPStan version, got ' . $report['phpstanVersion']);
            self::assertWholeProjectIsListedByFile($source, $report);
        }

        foreach (self::reports(['Order.php']) as $source => $report) {
            self::assertEveryIssueIsAccountedFor($source, 6, $report);
            self::assertUnknownClassComesFirst($source, $report['clusters'][0]);
            self::assertUndefinedMethodExplainsMixed($source, $report['clusters']);
        }

        foreach (self::reports(['Cart.php', 'FormatsPrice.php']) as $source => $report) {
            self::assertEveryIssueIsAccountedFor($source, 5, $report);
            self::assertTraitErrorsPointToTheTrait($source, $report['clusters']);
        }

        foreach (self::reports(['InvoiceService.php', 'ReminderService.php', 'Queue/Mailer.php']) as $source => $report) {
            self::assertEveryIssueIsAccountedFor($source, 5, $report);
            self::assertCallSitesShareOneCluster($source, $report['clusters']);
            self::assertDefinitionsNameTheRealDeclaration($source, $report['clusters']);
        }
    }

    /**
     * The JSON export has no PHPStan reflection, but an agent must not get a different report because of that.
     *
     * @param list<string> $files of the shop, or none for the whole shop
     * @return array<string, Report>
     */
    private static function reports(array $files): array
    {
        $root = dirname(__DIR__, 2);
        $config = $root . '/tests/Config/phpstan-agent-shop.neon';
        $paths = array_map(static fn (string $file): string => $root . '/tests/Fixture/Shop/' . $file, $files);

        [$toon, $exitCode] = TestCase::runPhpstan($root, $config, 'agent', paths: $paths);
        TestCase::assertSame(1, $exitCode, 'The shop fixture should have issues.');
        [$json] = TestCase::runPhpstan($root, $config, 'json', paths: $paths);

        $reports = [];
        foreach (['CLI' => $toon, 'JSON export' => (new AgentErrorFormatter())->formatPhpstanJsonExport($json)] as $source => $report) {
            // Paths are relative to the working directory of the run.
            /** @var Report $decoded */
            $decoded = Toon::decode(str_replace($root . '/', '', $report));
            $reports[$source] = $decoded;
        }

        return $reports;
    }

    /**
     * With code, this report would have more lines than agents read at once.
     *
     * @param Report $report
     */
    private static function assertWholeProjectIsListedByFile(string $source, array $report): void
    {
        $files = $report['files'] ?? [];

        TestCase::assertSame(17, $report['summary']['totalIssues'], $source . ' should count all issues.');
        TestCase::assertSame(17, count(array_merge(...array_values($files))), $source . ' should list every issue.');
        TestCase::assertSame('tests/Fixture/Shop/Order.php', array_key_first($files), $source . ' should start with the file that has the missing class.');
        TestCase::assertSame([
            ['location' => 'tests/Fixture/Shop/Customer.php:7-20', 'code' => 'final class Customer'],
            ['location' => 'tests/Fixture/Shop/FormatsPrice.php:9-12', 'code' => 'public function formatPrice(int $cents): string'],
            ['location' => 'tests/Fixture/Shop/Mailer.php:12-15', 'code' => 'public function send(string $recipient, string $body): void'],
        ], $report['declarations'] ?? [], $source . ' should show each declaration from another place once.');
    }

    /**
     * @param Report $report
     */
    private static function assertEveryIssueIsAccountedFor(string $source, int $expected, array $report): void
    {
        $issues = array_sum(array_map(static fn (array $cluster): int => $cluster['issueCount'] ?? 1, $report['clusters']));

        TestCase::assertSame($expected, $report['summary']['totalIssues'], $source . ' should count all issues.');
        TestCase::assertSame($expected, $issues, $source . ' should assign every issue to a cluster.');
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
