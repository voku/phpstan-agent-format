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

final class PhpSymbolScanner
{
    private const MAX_CACHE = 50;

    /**
     * @var array<string, list<array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}>>
     */
    private array $cache = [];

    /**
     * @return array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}|null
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
     * @return array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}|null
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

                if (!$this->symbolMatches($declaration['symbol'], $candidate['symbol'])) {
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
     * @return list<array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}>
     */
    private function declarations(string $file): array
    {
        $realPath = is_file($file) ? realpath($file) : false;
        if ($realPath === false) {
            throw new RuntimeException(sprintf('Could not scan PHP symbols because file does not exist: %s', $file));
        }

        if (isset($this->cache[$realPath])) {
            $declarations = $this->cache[$realPath];
            unset($this->cache[$realPath]);

            return $this->cache[$realPath] = $declarations;
        }

        if (count($this->cache) >= self::MAX_CACHE) {
            array_shift($this->cache);
        }

        return $this->cache[$realPath] = $this->scan($realPath);
    }

    /**
     * @return list<array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}>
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
     * @param list<array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}> $declarations
     */
    private function appendClassLikeDeclarations(array &$declarations, BasePHPClass $class, string $kind): void
    {
        $className = $this->shortName($class->name);
        $classFile = $class->file ?? '';
        $declarations[] = [
            'file' => $classFile,
            'line' => $class->line ?? 0,
            'endLine' => $this->normalizeEndLine($class->line ?? 0, $class->endLine ?? null),
            'symbol' => $class->name,
            'kind' => $kind,
            'attributes' => $this->attributeLabels($class->attributes),
        ];

        foreach ($class->methods as $method) {
            $declarations[] = $this->declarationFromFunction($method, 'method', $className);
        }
        foreach ($class->properties as $property) {
            $declarations[] = $this->declarationFromProperty($property, $classFile, $className);
        }
        foreach ($class->constants as $constant) {
            $declarations[] = $this->declarationFromConstant($constant, $classFile, $className);
        }
    }

    /**
     * @return array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}
     */
    private function declarationFromFunction(PHPFunction $function, string $kind, ?string $className = null): array
    {
        return [
            'file' => $function->file ?? '',
            'line' => $function->line ?? 0,
            'endLine' => $this->normalizeEndLine($function->line ?? 0, $function->endLine ?? null),
            'symbol' => $className !== null ? $className . '::' . $function->name : $function->name,
            'kind' => $kind,
            'attributes' => $this->functionAttributeLabels($function),
        ];
    }

    /**
     * @return array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}
     */
    private function declarationFromProperty(PHPProperty $property, string $classFile, string $className): array
    {
        return [
            'file' => $property->file ?? $classFile,
            'line' => $property->line ?? 0,
            'endLine' => $this->normalizeEndLine($property->line ?? 0, $property->endLine ?? null),
            'symbol' => $className . '::$' . $property->name,
            'kind' => 'property',
            'attributes' => $this->attributeLabels($property->attributes),
        ];
    }

    /**
     * @return array{file:string,line:int,endLine:int|null,symbol:string,kind:string,attributes:list<string>}
     */
    private function declarationFromConstant(PHPConst $constant, string $classFile, ?string $className): array
    {
        return [
            'file' => $constant->file ?? $classFile,
            'line' => $constant->line ?? 0,
            'endLine' => $this->normalizeEndLine($constant->line ?? 0, $constant->endLine ?? null),
            'symbol' => $className !== null ? $className . '::' . $constant->name : $constant->name,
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
                $encoded = json_encode($this->normalizeAttributeArguments($attribute->arguments), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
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

            $normalized[$key] = $argument;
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

    private function symbolMatches(string $actual, string $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }

        if (str_contains($actual, '::') && str_contains($expected, '::')) {
            [$actualClass, $actualMember] = explode('::', $actual, 2);
            [$expectedClass, $expectedMember] = explode('::', $expected, 2);

            return $this->shortName($actualClass) === $this->shortName($expectedClass)
                && $this->shortName($actualMember) === $this->shortName($expectedMember);
        }

        return $this->shortName($actual) === $this->shortName($expected);
    }

    private function shortName(string $symbol): string
    {
        $symbol = trim($symbol);
        if (str_contains($symbol, '::')) {
            $parts = explode('::', $symbol);
            $last = $parts[array_key_last($parts)];
            return $last !== '' ? $last : $symbol;
        }
        if (str_contains($symbol, '\\')) {
            $parts = explode('\\', $symbol);
            $last = $parts[array_key_last($parts)];
            return $last !== '' ? $last : $symbol;
        }

        return ltrim($symbol, '$');
    }
}
