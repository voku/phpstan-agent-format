<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop;

final class CustomerRepository
{
    /** @var array<int, Customer> */
    private array $customers = [];

    public function find(int $id): ?Customer
    {
        return $this->customers[$id] ?? null;
    }
}
