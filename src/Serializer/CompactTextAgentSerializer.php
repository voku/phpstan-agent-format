<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Support\SingleLine;

/**
 * Everything needed to act (place, message, tip, declaration) without source snippets.
 */
final readonly class CompactTextAgentSerializer implements AgentSerializerInterface
{
    public function __construct(private LeanReport $leanReport = new LeanReport())
    {
    }

    public function serialize(PresentationResult $presentation): string
    {
        $root = $this->leanReport->build($presentation);

        $lines = [sprintf(
            'phpstan-agent-format totalIssues=%d %s%s%s%s%s',
            $presentation->totalIssues,
            isset($root['files'])
                ? sprintf('files=%d', count($root['files']))
                : sprintf('clusters=%d suppressed=%d', count($root['clusters'] ?? []), $root['summary']['suppressedDuplicates'] ?? 0),
            isset($root['omittedFiles']) ? sprintf(' omittedIssues=%d', $presentation->omittedIssues()) : '',
            $presentation->incomplete ? ' incomplete=true' : '',
            $presentation->fixableIssues > 0 ? sprintf(' fixable=%d', $presentation->fixableIssues) : '',
            $presentation->fixableIgnoredIssues > 0 ? sprintf(' fixableIgnored=%d', $presentation->fixableIgnoredIssues) : '',
        )];

        if (isset($root['identifierDocs'])) {
            $lines[] = 'docs: ' . $root['identifierDocs'];
        }

        if (isset($root['note'])) {
            $lines[] = $root['note'];
        }

        foreach ($root['repairGuide'] ?? [] as $guide) {
            $lines[] = sprintf('fix %s: %s', $guide['rules'] ?? $guide['kind'], $guide['repairStrategySummary']);
        }

        foreach ($root['files'] ?? [] as $file => $issues) {
            $lines[] = $file . ':';
            foreach ($issues as $issue) {
                $lines[] = '  ' . ltrim(sprintf('%s %s %s', $issue['lines'], self::word($issue['rule'] !== '' ? $issue['rule'] : 'n/a'), $issue['message']));
            }
        }

        foreach ($root['declarations'] ?? [] as $declaration) {
            $lines[] = sprintf('def: %s %s', $declaration['location'], $declaration['code']);
        }

        foreach ($root['clusters'] ?? [] as $cluster) {
            $lines[] = sprintf(
                '[%s] rule=%s kind=%s%s%s',
                $cluster['clusterId'],
                self::word($cluster['ruleIdentifier'] ?? 'n/a'),
                $cluster['kind'],
                isset($cluster['issueCount']) ? ' issues=' . $cluster['issueCount'] : '',
                isset($cluster['scope']) ? ' in ' . $cluster['scope'] : '',
            );

            $previousFile = null;
            foreach ($cluster['representativeIssues'] as $issue) {
                $location = $issue['location'] ?? (isset($issue['line']) ? $previousFile . ':' . $issue['line'] : null);
                $lines[] = $this->issueLine($location, $issue['rule'] ?? null, $issue['message'], $previousFile)
                    . (isset($issue['fixable']) ? ' [fixable]' : '');
                if (isset($issue['tip'])) {
                    $lines[] = '    tip: ' . $issue['tip'];
                }
                if (isset($issue['definition'])) {
                    $lines[] = '    def: ' . $issue['definition'];
                }
            }

            foreach ($cluster['additionalIssues'] ?? [] as $issue) {
                $location = isset($issue['line']) ? $previousFile . ':' . $issue['line'] : (string) ($issue['location'] ?? '');
                $rule = isset($issue['rule']) && $issue['rule'] !== ($cluster['ruleIdentifier'] ?? null) ? (string) $issue['rule'] : null;
                $lines[] = $this->issueLine($location, $rule, (string) $issue['message'], $previousFile);
            }

            if (isset($cluster['additionalIssuesOmitted'])) {
                $lines[] = sprintf('  … %d more messages, see the line numbers', $cluster['additionalIssuesOmitted']);
            }

            if (isset($cluster['affectedFiles'])) {
                $lines[] = '  all: ' . implode(' ', $cluster['affectedFiles']);
            }
        }

        if (isset($root['omittedFiles'])) {
            $lines[] = 'omitted:';
            foreach ($root['omittedFiles'] as $entry) {
                $lines[] = rtrim(sprintf('  %s(%d) %s', $entry['file'], $entry['issues'], self::word($entry['rules'])));
            }
        }

        if (isset($root['nextStep'])) {
            $lines[] = $root['nextStep'];
        }

        foreach ($root['notices'] ?? [] as $notice) {
            $subject = isset($notice['subject']) ? sprintf(' subject=%s', self::word($notice['subject'])) : '';
            $line = sprintf('notice[%s] advisory%s title=%s msg=%s', self::word($notice['id']), $subject, SingleLine::quote($notice['title']), SingleLine::quote($notice['message']));
            if ($notice['refs'] !== []) {
                $line .= ' refs=' . json_encode($notice['refs'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
            }
            $lines[] = $line;
        }

        // Every entry is one line. A line break inside a text from outside would start an entry of its own.
        return implode("\n", array_map(SingleLine::flatten(...), $lines)) . "\n";
    }

    /**
     * Prints the path only when it changes, `:12` belongs to the file above.
     */
    private function issueLine(?string $location, ?string $rule, string $message, ?string &$previousFile): string
    {
        $prefix = '';
        if ($location !== null && $location !== '') {
            $position = (int) strrpos($location, ':');
            $file = substr($location, 0, $position);
            $prefix = $file === $previousFile ? substr($location, $position) . ' ' : $location . ' ';
            $previousFile = $file;
        }

        return '  ' . $prefix . ($rule !== null ? '(' . $rule . ') ' : '') . $message;
    }

    /**
     * For values without quotes around them: rule identifiers and notice ids. Backslashes of class names stay as they are.
     */
    private static function word(string $text): string
    {
        return str_replace('"', '\"', SingleLine::flatten($text));
    }
}
