<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture;

/**
 * The error must be further down than the last line of TraitErrorUser.php.
 */
trait TraitError
{
    public function brokenReturn(): int
    {
        return 'not an int';
    }
}
