<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Dto;

final readonly class FileLocation
{
    /** Shown for errors that belong to no file. It is a valid file name too, so check $isPlaceholder. */
    public const NO_FILE = 'unknown.php';

    public function __construct(
        public string $file,
        public int $line,
        public bool $isPlaceholder = false,
    ) {
    }

    public static function none(): self
    {
        return new self(self::NO_FILE, 1, true);
    }

    /**
     * @return array{file:string,line:int}
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'line' => $this->line,
        ];
    }
}
