<?php

/**
 * @param array{foo: string, ...} $value
 * @return array{foo: int, ...}
 */
function unsealedShapeFixture(array $value): array
{
    return $value;
}
