<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Support;

use ReflectionMethod;

/**
 * Reads public methods that not every supported PHPStan version, imported error or test double has.
 */
final class OptionalGetter
{
    /**
     * @return mixed null if there is no such public method
     */
    public static function call(object $object, string $method): mixed
    {
        // __call() can make a missing or inaccessible method appear callable, which proves nothing about the object.
        if (!method_exists($object, $method) || !(new ReflectionMethod($object, $method))->isPublic()) {
            return null;
        }

        $callable = [$object, $method];

        return is_callable($callable) ? $callable() : null;
    }
}
