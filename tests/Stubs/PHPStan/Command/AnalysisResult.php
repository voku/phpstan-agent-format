<?php

declare(strict_types=1);

namespace PHPStan\Command;

if (class_exists(AnalysisResult::class, false)) {
    return;
}

final class AnalysisResult
{
    /**
     * @param list<object> $fileSpecificErrors
     * @param list<object|string> $notFileSpecificErrors
     * @param list<object> $fixableIgnoredErrors
     */
    public function __construct(
        private array $fileSpecificErrors,
        private array $notFileSpecificErrors = [],
        private ?string $projectConfigFile = null,
        private array $fixableIgnoredErrors = [],
    ) {
    }

    /**
     * @return list<object>
     */
    public function getFileSpecificErrors(): array
    {
        return $this->fileSpecificErrors;
    }

    /**
     * @return list<object|string>
     */
    public function getNotFileSpecificErrors(): array
    {
        return $this->notFileSpecificErrors;
    }

    public function getProjectConfigFile(): ?string
    {
        return $this->projectConfigFile;
    }

    /**
     * @return list<object>
     */
    public function getFixableIgnoredErrors(): array
    {
        return $this->fixableIgnoredErrors;
    }

    public function hasErrors(): bool
    {
        return $this->fileSpecificErrors !== [] || $this->notFileSpecificErrors !== [];
    }
}
