<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

/**
 * Shortens absolute paths to paths an agent can use from the directory PHPStan was started in.
 */
final readonly class ProjectPath
{
    private string $root;

    public function __construct(?string $root = null)
    {
        $root ??= getcwd();
        $this->root = is_string($root) ? rtrim(str_replace('\\', '/', $root), '/') : '';
    }

    public function relative(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return $this->root !== '' && str_starts_with($path, $this->root . '/')
            ? substr($path, strlen($this->root) + 1)
            : $path;
    }
}
