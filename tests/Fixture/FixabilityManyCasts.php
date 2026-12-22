<?php

declare(strict_types=1);

/**
 * @return list<int>
 */
function manyFixableCastsFixture(int $a, int $b, int $c, int $d, int $e): array
{
    return [
        (int) $a,
        (int) $b,
        (int) $c,
        (int) $d,
        (int) $e,
    ];
}
