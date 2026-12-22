<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Queue;

use Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Cart;
use Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Mailer as DirectMailer;

final class Mailer
{
    public function __construct(private DirectMailer $mailer)
    {
    }

    public function send(string $recipient, Cart $cart): void
    {
        $this->mailer->send($recipient, $cart->formatPrice('100'));
    }
}
