<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop;

final class Order
{
    use FormatsPrice;

    public function ship(Customer $customer): string
    {
        return $customer->shippingAddress();
    }

    public function bill(Customer $customer): string
    {
        return $customer->billingAddress();
    }

    public function export(CsvWriter $writer): void
    {
        $writer->write($this);
    }
}
