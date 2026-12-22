<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop;

final class Customer
{
    public function __construct(private string $email)
    {
    }

    /**
     * @return non-empty-string|null
     */
    public function email(): ?string
    {
        return $this->email !== '' ? $this->email : null;
    }
}
