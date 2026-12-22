<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture;

use InvalidArgumentException;

abstract class IdentifierFamiliesParent
{
    abstract public function overridden(): void;
}

final class IdentifierFamilies extends IdentifierFamiliesParent
{
    public function overridden(): void
    {
        echo 'overridden';
    }

    public function overwritten(): int
    {
        $value = 1;
        $value = 2;

        return $value;
    }

    private function tooWide(int $value, int $unused): ?int
    {
        return $value + 1;
    }

    public function callTooWide(): ?int
    {
        return $this->tooWide(1, 2);
    }

    /** @phpstan-pure */
    public function impure(): int
    {
        echo 'impure';

        return 1;
    }

    public function noEffect(string $value): void
    {
        strlen($value);
    }

    public function missingReturn(int $value): int
    {
        if ($value > 1) {
            return $value;
        }
    }

    /** @throws InvalidArgumentException */
    public function throwsNothing(): void
    {
        echo 'nothing';
    }

    public function unknownFunction(): void
    {
        identifierFamiliesUnknownFunction();
    }

    public function debug(?string $value): void
    {
        \PHPStan\dumpType($value);
    }
}
