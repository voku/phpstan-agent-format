<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Dto;

/**
 * One distinct message of a file with every line it is reported for.
 */
final readonly class ListedIssue
{
    /**
     * @param ?string $file null for errors without a file, such as invalid configuration
     * @param non-empty-list<int> $lines one per issue, so a line can be in it more than once
     */
    public function __construct(
        public ?string $file,
        public ?string $ruleIdentifier,
        public string $message,
        public array $lines,
        public string $kind,
        public FixHint $fixHint,
        public ?string $tip = null,
        public bool $fixable = false,
    ) {
    }

    /**
     * @return list<int>
     */
    public function distinctLines(): array
    {
        $lines = array_values(array_unique($this->lines));
        sort($lines);

        return $lines;
    }
}
