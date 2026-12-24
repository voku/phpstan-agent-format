<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture;

interface OverridableMethod
{
    /**
     * @return int
     */
    public function price(string $sku);
}

class OverridingMethod implements OverridableMethod
{
    /**
     * @return string
     */
    public function price(string $sku)
    {
        return $sku;
    }
}

function overridableMethodFixture(OverridableMethod $rule): int
{
    return $rule->price('sku', 'extra');
}
