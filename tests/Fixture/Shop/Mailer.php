<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture\Shop;

final class Mailer
{
    /**
     * @param non-empty-string $recipient
     */
    public function send(string $recipient, string $body): void
    {
        mail($recipient, 'Shop', $body);
    }
}
