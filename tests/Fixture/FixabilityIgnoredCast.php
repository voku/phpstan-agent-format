<?php

declare(strict_types=1);

function ignoredFixableCastFixture(int $value): int
{
    return (int) $value; // @phpstan-ignore cast.useless
}
