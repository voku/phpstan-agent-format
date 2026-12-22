<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop;

trait FormatsPrice
{
    public function formatPrice(int $cents): string
    {
        return $cents / 100;
    }
}
