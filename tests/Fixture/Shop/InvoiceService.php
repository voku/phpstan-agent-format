<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop;

final class InvoiceService
{
    public function __construct(private CustomerRepository $customers, private Mailer $mailer)
    {
    }

    public function notify(int $customerId): void
    {
        $customer = $this->customers->find($customerId);

        $this->mailer->send($customer->email(), 'Your invoice is ready.');
    }
}
