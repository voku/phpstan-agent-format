<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Context;

use RuntimeException;
use Throwable;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;
use voku\SimplePhpParser\Model\BasePHPClass;
use voku\SimplePhpParser\Model\PHPAttribute;
use voku\SimplePhpParser\Model\PHPConst;
use voku\SimplePhpParser\Model\PHPFunction;
use voku\SimplePhpParser\Model\PHPProperty;
use voku\SimplePhpParser\Parsers\PhpCodeParser;
use voku\SimplePhpParser\Parsers\Helper\ParserContainer;

/**
 * `symbol` is the short name for reports, `qualifiedSymbol` the one to compare with PHPStan messages.
 *
 * @phpstan-type Declaration array{file:string,line:int,endLine:int|null,symbol:string,qualifiedSymbol:string,kind:string,attributes:list<string>}
 */
final class PhpSymbolScanner
{
    private const MAX_CACHE = 50;

    /**
     * @var array<string, list<Declaration>>
     */
    private array $cache = [];

    /**
     * @return Declaration|null
     */
    public function findNearestDeclaration(string $file, int $line): ?array
    {
        $declarations = $this->declarations($file);
        $file = realpath($file);
        $nearest = null;

        foreach ($declarations as $declaration) {
            if ($declaration['file'] !== $file || $declaration['line'] > $line || ($declaration['endLine'] !== null && $declaration['endLine'] < $line)) {
                continue;
            }
            if ($nearest === null || $declaration['line'] > $nearest['line']) {
                $nearest = $declaration;
            }
        }

        return $nearest;
    }

    /**
     * The declaration of the symbol itself, or null when it is unknown in this file. The `file` of the result differs
     * from the given one when a class gets the member from a trait or parent.
     *
     * @return Declaration|null
     */
    public function findSymbolDeclaration(string $file, int $line, SymbolContext $symbolContext): ?array
    {
        $declarations = $this->declarations($file);
        $candidates = $this->candidateSymbols($symbolContext);

        foreach ($candidates as $candidate) {
            $best = null;
            foreach ($declarations as $declaration) {
                if ($declaration['kind'] !== $candidate['kind']) {
                    continue;
                }

                if (ltrim($declaration['qualifiedSymbol'], '\\') !== ltrim($candidate['symbol'], '\\')) {
                    continue;
                }

                if ($best === null || abs($declaration['line'] - $line) < abs($best['line'] - $line)) {
                    $best = $declaration;
                }
            }

            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    private function parserContainer(string $file): ParserContainer
    {
        try {
            return PhpCodeParser::getPhpFiles($file);
        } catch (Throwable $throwable) {
            throw new RuntimeException(sprintf('Could not scan PHP symbols in file: %s', $file), 0, $throwable);
        }
    }

    /**
     * @return list<Declaration>
     */
    private function declarations(string $file): array
    {
        $realPath = is_file($file) ? realpath($file) : false;
        if ($realPath === false) {
            throw new RuntimeException(sprintf('Could not scan PHP symbols because file does not exist: %s', $file));
        }

        // A reused formatter must see edits.
        $key = $realPath . '|' . md5_file($realPath);
        if (isset($this->cache[$key])) {
            $declarations = $this->cache[$key];
            unset($this->cache[$key]);

            return $this->cache[$key] = $declarations;
        }

        if (count($this->cache) >= self::MAX_CACHE) {
            array_shift($this->cache);
        }

        return $this->cache[$key] = $this->scan($realPath);
    }

    /**
     * @return list<Declaration>
     */
    private function scan(string $file): array
    {
        $container = $this->parserContainer($file);
        $declarations = [];

        foreach ($container->getFunctions() as $function) {
            $declarations[] = $this->declarationFromFunction($function, 'function');
        }

        foreach ($container->getClasses() as $class) {
            $this->appendClassLikeDeclarations($declarations, $class, 'class');
        }
        foreach ($container->getInterfaces() as $interface) {
            $this->appendClassLikeDeclarations($declarations, $interface, 'interface');
        }
        foreach ($container->getTraits() as $trait) {
            $this->appendClassLikeDeclarations($declarations, $trait, 'trait');
        }
        foreach ($container->getEnums() as $enum) {
            $this->appendClassLikeDeclarations($declarations, $enum, 'enum');
        }
        foreach ($container->getConstants() as $constant) {
            $declarations[] = $this->declarationFromConstant($constant, $file, null);
        }

        usort($declarations, static function (array $a, array $b): int {
            return [$a['line'], $a['kind'], $a['symbol']] <=> [$b['line'], $b['kind'], $b['symbol']];
        });

        // Members of a class can come from a trait or parent in another file, and built-in ones have no file at all.
        $located = [];
        foreach ($declarations as $declaration) {
            $declaringFile = $declaration['file'] !== '' ? realpath($declaration['file']) : $file;
            if ($declaration['line'] > 0 && $declaringFile !== false) {
                $located[] = ['file' => $declaringFile] + $declaration;
            }
        }

        return $located;
    }

    /**
     * @param list<Declaration> $declarations
     */
    private function appendClassLikeDeclarations(array &$declarations, BasePHPClass $class, string $kind): void
    {
        $classFile = $class->file ?? '';
        $declarations[] = [
            'file' => $classFile,
            'line' => $class->line ?? 0,
            'endLine' => $this->normalizeEndLine($class->line ?? 0, $class->endLine ?? null),
            'symbol' => $class->name,
            'qualifiedSymbol' => $class->name,
            'kind' => $kind,
            'attributes' => $this->attributeLabels($class->attributes),
        ];

        foreach ($class->methods as $method) {
            $declarations[] = $this->declarationFromFunction($method, 'method', $class->name);
        }
        foreach ($class->properties as $property) {
            $declarations[] = $this->declarationFromProperty($property, $classFile, $class->name);
        }
        foreach ($class->constants as $constant) {
            $declarations[] = $this->declarationFromConstant($constant, $classFile, $class->name);
        }
    }

    /**
     * @return Declaration
     */
    private function declarationFromFunction(PHPFunction $function, string $kind, ?string $className = null): array
    {
        return [
            'file' => $function->file ?? '',
            'line' => $function->line ?? 0,
            'endLine' => $this->normalizeEndLine($function->line ?? 0, $function->endLine ?? null),
            'symbol' => $className !== null ? $this->shortName($className) . '::' . $function->name : $function->name,
            'qualifiedSymbol' => $className !== null ? $className . '::' . $function->name : $function->name,
            'kind' => $kind,
            'attributes' => $this->functionAttributeLabels($function),
        ];
    }

    /**
     * @return Declaration
     */
    private function declarationFromProperty(PHPProperty $property, string $classFile, string $className): array
    {
        return [
            'file' => $property->file ?? $classFile,
            'line' => $property->line ?? 0,
            'endLine' => $this->normalizeEndLine($property->line ?? 0, $property->endLine ?? null),
            'symbol' => $this->shortName($className) . '::$' . $property->name,
            'qualifiedSymbol' => $className . '::$' . $property->name,
            'kind' => 'property',
            'attributes' => $this->attributeLabels($property->attributes),
        ];
    }

    /**
     * @return Declaration
     */
    private function declarationFromConstant(PHPConst $constant, string $classFile, ?string $className): array
    {
        return [
            'file' => $constant->file ?? $classFile,
            'line' => $constant->line ?? 0,
            'endLine' => $this->normalizeEndLine($constant->line ?? 0, $constant->endLine ?? null),
            'symbol' => $className !== null ? $this->shortName($className) . '::' . $constant->name : $constant->name,
            'qualifiedSymbol' => $className !== null ? $className . '::' . $constant->name : $constant->name,
            'kind' => 'constant',
            'attributes' => $this->attributeLabels($constant->attributes),
        ];
    }


    private function normalizeEndLine(int $line, ?int $endLine): ?int
    {
        if ($endLine === null || $endLine < 1) {
            return null;
        }

        return max($line, $endLine);
    }

    /**
     * @param array<int|string, PHPAttribute> $attributes
     * @return list<string>
     */
    private function attributeLabels(array $attributes, ?string $prefix = null): array
    {
        $labels = [];
        foreach ($attributes as $attribute) {
            $label = $attribute->name;
            if ($attribute->arguments !== []) {
                $encoded = json_encode($this->normalizeAttributeArguments($attribute->arguments), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                $label .= '(' . $encoded . ')';
            }
            $labels[] = $prefix !== null ? $prefix . ': ' . $label : $label;
        }

        return $labels;
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @return array<int|string, mixed>
     */
    private function normalizeAttributeArguments(array $arguments): array
    {
        $normalized = [];
        foreach ($arguments as $key => $argument) {
            if ($argument instanceof \UnitEnum) {
                $normalized[$key] = $argument::class . '::' . $argument->name;
                continue;
            }

            if (is_array($argument)) {
                $normalized[$key] = $this->normalizeAttributeArguments($argument);
                continue;
            }

            // JSON has no INF and NAN.
            $normalized[$key] = is_float($argument) && !is_finite($argument) ? (string) $argument : $argument;
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function functionAttributeLabels(PHPFunction $function): array
    {
        $labels = $this->attributeLabels($function->attributes);
        foreach ($function->parameters as $parameter) {
            foreach ($this->attributeLabels($parameter->attributes, 'param $' . $parameter->name) as $label) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * @return list<array{kind:string,symbol:string}>
     */
    private function candidateSymbols(SymbolContext $context): array
    {
        $candidates = [];
        if ($context->methodName !== null) {
            $method = $context->methodName;
            $symbol = $context->className !== null && !str_contains($method, '::')
                ? $context->className . '::' . $method
                : $method;
            // "Cannot call method trim() on string" names no class: a local method called trim() is unrelated.
            if (str_contains($symbol, '::')) {
                $candidates[] = ['kind' => 'method', 'symbol' => $symbol];
            }
        }
        if ($context->functionName !== null) {
            $candidates[] = ['kind' => 'function', 'symbol' => $context->functionName];
        }
        if ($context->propertyName !== null && $context->className !== null) {
            $candidates[] = ['kind' => 'property', 'symbol' => $context->className . '::$' . ltrim($context->propertyName, '$')];
        }
        if ($context->className !== null) {
            foreach (['class', 'interface', 'trait', 'enum'] as $kind) {
                $candidates[] = ['kind' => $kind, 'symbol' => $context->className];
            }
        }

        return $candidates;
    }

    private function shortName(string $className): string
    {
        $separator = strrpos($className, '\\');

        return $separator !== false ? substr($className, $separator + 1) : $className;
    }
}
