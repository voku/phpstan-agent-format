<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop;

final class Cart
{
    use FormatsPrice;

    /**
     * @param array<string, mixed> $payload
     */
    public function total(array $payload): int
    {
        $total = 0;
        foreach ($payload['items'] as $item) {
            $total += $item['price'] * $item['quantity'];
        }

        return $total;
    }
}
