<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop;

final class ReminderService
{
    public function __construct(private Mailer $mailer)
    {
    }

    public function remind(Customer $customer): void
    {
        $this->mailer->send($customer->email(), 'Please pay your invoice.');
    }
}
