<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Dto;

final readonly class RelatedDefinition
{
    /** The declaration of the symbol the message talks about, possibly in another file. */
    public const RELATION_TARGET = 'target';

    /** Only the declaration around the reported line; the symbol itself could not be resolved. */
    public const RELATION_ENCLOSING = 'enclosing';

    /**
     * @param list<string> $snippet
     * @param list<string> $attributes
     */
    public function __construct(
        public string $file,
        public int $line,
        public string $symbol,
        public string $kind,
        public array $snippet,
        public array $attributes = [],
        public ?int $endLine = null,
        public string $relation = self::RELATION_TARGET,
    ) {
    }

    public function lastLine(): int
    {
        return max($this->line, $this->endLine ?? $this->line);
    }

    public function surrounds(FileLocation $location): bool
    {
        return $this->file === $location->file && $this->line <= $location->line && $location->line <= $this->lastLine();
    }

    /**
     * @return array{file:string,line:int,endLine:int|null,symbol:string,kind:string,snippet:list<string>,attributes:list<string>,relation:string}
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'line' => $this->line,
            'endLine' => $this->endLine,
            'symbol' => $this->symbol,
            'kind' => $this->kind,
            'snippet' => $this->snippet,
            'attributes' => $this->attributes,
            'relation' => $this->relation,
        ];
    }
}
