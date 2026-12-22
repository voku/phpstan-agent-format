<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Context;

use Composer\Autoload\ClassLoader;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\Reflection\ReflectionProvider;
use Throwable;

/**
 * Finds the file that declares a class or function without loading project code.
 *
 * Inside PHPStan the reflection provider knows every analysed and scanned symbol. For converted JSON exports only the
 * registered Composer autoloaders are available, so functions stay unresolved there.
 */
final readonly class SymbolFileLocator
{
    public function __construct(private ?ReflectionProvider $reflectionProvider = null)
    {
    }

    public function classFile(string $className): ?string
    {
        $className = ltrim($className, '\\');
        if ($className === '') {
            return null;
        }

        return $this->existingFile($this->reflectedClassFile($className) ?? $this->autoloadedClassFile($className));
    }

    public function functionFile(string $functionName): ?string
    {
        $functionName = ltrim($functionName, '\\');
        if ($functionName === '' || $this->reflectionProvider === null) {
            return null;
        }

        try {
            $name = new FullyQualified($functionName);

            return $this->reflectionProvider->hasFunction($name, null)
                ? $this->existingFile($this->reflectionProvider->getFunction($name, null)->getFileName())
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function reflectedClassFile(string $className): ?string
    {
        // Definitions are a convenience: broken project code must never break the report.
        try {
            return $this->reflectionProvider !== null && $this->reflectionProvider->hasClass($className)
                ? $this->reflectionProvider->getClass($className)->getFileName()
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function autoloadedClassFile(string $className): ?string
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($className);
            if (is_string($file)) {
                return $file;
            }
        }

        return null;
    }

    private function existingFile(?string $file): ?string
    {
        // Built-in symbols point into the stubs inside phpstan.phar, which an agent can neither open nor change.
        if ($file === null || str_starts_with($file, 'phar://') || !is_file($file)) {
            return null;
        }

        $realPath = realpath($file);

        return $realPath !== false ? $realPath : $file;
    }
}
