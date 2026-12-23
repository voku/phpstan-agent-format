<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;
use Voku\PhpstanAgentFormat\Support\SingleLine;

final readonly class MarkdownAgentSerializer implements AgentSerializerInterface
{
    public function __construct(private LeanReport $leanReport = new LeanReport())
    {
    }

    public function serialize(PresentationResult $presentation): string
    {
        $root = $this->leanReport->build($presentation);

        $lines = [
            '# PHPStan Agent Repair Envelope',
            '',
            sprintf('- Total issues: %d', $presentation->totalIssues),
        ];
        if (isset($root['files'])) {
            $lines[] = sprintf('- Files: %d', count($root['files']));
        } else {
            $lines[] = sprintf('- Clusters: %d', count($root['clusters'] ?? []));
            $lines[] = sprintf('- Suppressed duplicates: %d', $root['summary']['suppressedDuplicates'] ?? 0);
        }
        if ($presentation->fixableIssues > 0) {
            $lines[] = sprintf('- Fixable by `phpstan analyse --fix`: %d', $presentation->fixableIssues);
        }
        if ($presentation->fixableIgnoredIssues > 0) {
            $lines[] = sprintf('- Ignored, fixable by `phpstan analyse --fix-ignored`: %d', $presentation->fixableIgnoredIssues);
        }
        if (isset($root['identifierDocs'])) {
            $lines[] = sprintf('- Rule documentation: %s', self::code($root['identifierDocs']));
        }
        if (isset($root['note'])) {
            $lines[] = sprintf('- %s', $root['note']);
        }
        if (isset($root['nextStep'])) {
            $lines[] = sprintf('- %s', $root['nextStep']);
        }
        $lines[] = '';

        if (isset($root['repairGuide'])) {
            $lines[] = '## Repair guide';
            foreach ($root['repairGuide'] as $guide) {
                $lines[] = sprintf('- %s: %s %s', $guide['rules'] ?? $guide['kind'], $guide['rootCauseSummary'], $guide['repairStrategySummary']);
            }
            $lines[] = '';
        }

        foreach ($root['files'] ?? [] as $file => $issues) {
            $lines[] = '## ' . self::code($file);
            foreach ($issues as $issue) {
                $lines[] = sprintf(
                    '- %s%s%s',
                    $issue['lines'] !== '' ? $issue['lines'] . ' ' : '',
                    $issue['rule'] !== '' ? self::code($issue['rule']) . ' ' : '',
                    self::literal($issue['message']),
                );
            }
            $lines[] = '';
        }

        if (isset($root['declarations'])) {
            $lines[] = '## Declarations';
            foreach ($root['declarations'] as $declaration) {
                $lines[] = sprintf('- %s %s', self::code($declaration['location']), self::literal($declaration['code']));
            }
            $lines[] = '';
        }

        foreach ($root['clusters'] ?? [] as $cluster) {
            $lines[] = sprintf('## [%s] %s', $cluster['kind'], $cluster['clusterId']);
            $lines[] = sprintf('- Rule: %s', self::code($cluster['ruleIdentifier'] ?? 'n/a'));
            if (isset($cluster['issueCount'])) {
                $lines[] = sprintf('- Issues: %d', $cluster['issueCount']);
            }
            if (isset($cluster['scope'])) {
                $lines[] = sprintf('- Scope: %s', $cluster['scope']);
            }
            if (isset($cluster['affectedFiles'])) {
                $lines[] = sprintf('- All locations: %s', implode(' ', $cluster['affectedFiles']));
            }

            foreach ($cluster['representativeIssues'] as $issue) {
                $lines[] = sprintf(
                    '  - %s%s%s%s',
                    match (true) {
                        isset($issue['location']) => self::code($issue['location']) . ' ',
                        isset($issue['line']) => '`line ' . $issue['line'] . '` ',
                        default => '',
                    },
                    isset($issue['rule']) ? '(' . self::code($issue['rule']) . ') ' : '',
                    self::literal($issue['message']),
                    isset($issue['fixable']) ? ' [fixable]' : '',
                );
                if (isset($issue['tip'])) {
                    $lines[] = '    - Tip: ' . self::literal($issue['tip']);
                }
                if (isset($issue['definition'])) {
                    $lines[] = '    - Definition: ' . self::literal($issue['definition']);
                }
                if (isset($issue['snippet'])) {
                    $lines = [...$lines, ...$this->codeBlock($issue['snippet']['startLine'], $issue['snippet']['lines'])];
                }
            }

            foreach ($cluster['additionalIssues'] ?? [] as $issue) {
                $lines[] = sprintf(
                    '  - %s %s%s',
                    self::code(isset($issue['line']) ? 'line ' . $issue['line'] : (string) ($issue['location'] ?? '')),
                    isset($issue['rule']) && $issue['rule'] !== ($cluster['ruleIdentifier'] ?? null) ? '(' . self::code((string) $issue['rule']) . ') ' : '',
                    self::literal((string) $issue['message']),
                );
            }

            if (isset($cluster['additionalIssuesOmitted'])) {
                $lines[] = sprintf('  - … %d more messages, see all locations', $cluster['additionalIssuesOmitted']);
            }

            $lines[] = '';
        }

        if (isset($root['omittedFiles'])) {
            $lines[] = '## Not shown';
            foreach ($root['omittedFiles'] as $entry) {
                $lines[] = sprintf('- %s: %d issues%s', self::code($entry['file']), $entry['issues'], $entry['rules'] !== '' ? ' ' . self::code($entry['rules']) : '');
            }
            $lines[] = '';
        }

        if (isset($root['notices'])) {
            $lines[] = '## Architecture notices (advisory)';
            $lines[] = PresentationResult::NOTICES_ADVISORY;
            $lines[] = '';
            foreach ($root['notices'] as $notice) {
                $lines[] = sprintf('- %s %s: %s', self::code($notice['subject'] ?? $notice['id']), self::literal($notice['title']), self::literal($notice['message']));
                foreach ($notice['refs'] as $ref) {
                    $lines[] = sprintf('  - ref: %s', self::literal($ref));
                }
            }
            $lines[] = '';
        }

        // Every entry is one line. A line break inside a text from outside would start a heading or a list item of its own.
        return implode("\n", array_map(SingleLine::flattenCode(...), $lines)) . "\n";
    }

    /**
     * Keeps text that rendered Markdown would change: `list<Error>` is an HTML tag, `image/*` and `__DIR__` are emphasis,
     * and `&nbsp;` and `\'` are escapes. Other text stays as it is.
     */
    private static function literal(string $text): string
    {
        return preg_match('~<[a-z/!?]|\*|\w_\b|&#?\w+;|\\\\[[:punct:]]|\]\(~i', $text) === 1 ? self::code($text) : $text;
    }

    private static function code(string $text): string
    {
        // A backtick would end the code span, so the fence has to be longer than any run of backticks in the text.
        preg_match_all('/`++/', $text, $runs);
        $fence = str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
        $padding = $fence === '`' ? '' : ' ';

        return $fence . $padding . $text . $padding . $fence;
    }

    /**
     * @param list<string> $code
     * @return list<string>
     */
    private function codeBlock(int $startLine, array $code): array
    {
        // Source code can contain fences itself, for example in heredocs or docblocks.
        $fence = '```';
        while (str_contains(implode("\n", $code), $fence)) {
            $fence .= '`';
        }

        $lines = ['    ' . $fence . 'php'];
        foreach ($code as $index => $line) {
            $lines[] = rtrim(sprintf('    %d: %s', $startLine + $index, $line));
        }
        $lines[] = '    ' . $fence;

        return $lines;
    }
}
