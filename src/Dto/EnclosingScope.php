<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Dto;

/**
 * The function, method or class that contains a reported line.
 */
final readonly class EnclosingScope
{
    public function __construct(
        public string $symbol,
        public int $startLine,
        public int $endLine,
        public string $namespace = '',
    ) {
    }

    /**
     * Distinguishes classes and functions with the same short name in one file.
     */
    public function id(): string
    {
        return $this->namespace !== '' ? $this->namespace . '\\' . $this->symbol : $this->symbol;
    }

    /**
     * @param callable(string): string $change applied to the names
     */
    public function map(callable $change): self
    {
        return new self($change($this->symbol), $this->startLine, $this->endLine, $change($this->namespace));
    }

    /**
     * @return array{symbol:string,startLine:int,endLine:int}
     */
    public function toArray(): array
    {
        return [
            'symbol' => $this->symbol,
            'startLine' => $this->startLine,
            'endLine' => $this->endLine,
        ];
    }
}
