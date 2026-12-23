<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Normalizer;

use PHPStan\Command\AnalysisResult;
use Voku\PhpstanAgentFormat\Classification\IssueClassifier;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Context\ContextExtractor;
use Voku\PhpstanAgentFormat\Context\ContextTraceBuilder;
use Voku\PhpstanAgentFormat\Context\EnclosingScopeLocator;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\FileLocation;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;
use Voku\PhpstanAgentFormat\Support\MetadataNormalizer;
use Voku\PhpstanAgentFormat\Support\OptionalGetter;
use Voku\PhpstanAgentFormat\Support\PhpstanTipHints;
use Voku\PhpstanAgentFormat\Support\TypeStrings;

final readonly class IssueNormalizer
{
    /**
     * Patterns that name the type of the offending value. They are anchored at the end of the message because literal
     * types can contain dots, commas and quotes.
     *
     * @var list<string>
     */
    private const TYPE_PATTERNS = [
        '/\bshould return (?<expected>.+?) but returns (?<inferred>.+?)\.?$/is',
        '/^(?:static )?property [^\s(]+ \((?<expected>.+)\) does not accept (?:default value of type |value of type )?(?<inferred>.+?)\.?$/is',
        '/\bcannot call (?:static )?method [A-Za-z_]\w*\(\) on (?<inferred>.+?)\.?$/is',
        '/\bcannot access (?:static )?property \$[A-Za-z_]\w* on (?<inferred>.+?)\.?$/is',
        '/\bcannot access (?:an )?offset\b.*? on (?<inferred>.+?)\.?$/is',
        '/\boffset .+? (?:does|might) not exist on (?<inferred>.+?)\.?$/is',
        '/\binvalid array key type (?<inferred>.+?)\.?$/is',
        '/^cannot cast (?<inferred>.+) to [\w-]+\.?$/is',
        '/^argument of an invalid type (?<inferred>.+) supplied for foreach\b/is',
        '/^part .+ \((?<inferred>.+)\) of encapsed string\b/is',
        '/^unary operation ".+?" on (?<inferred>.+) results in an error\.?$/is',
        '/\bdoes not accept(?: default value of type| value of type)? (?<inferred>.+?)\.?$/is',
        '/\bwith type (?<inferred>.+?) is not subtype of (?:native )?type .+?\.?$/is',
    ];

    /** Words that follow "function" or "class" in PHPStan messages without being a symbol. PHPStan writes them in lower case. */
    private const NOT_A_SYMBOL = ['should', 'has', 'is', 'of', 'with', 'in', 'on', 'to', 'that', 'does', 'constructor', 'name', 'string'];

    public function __construct(
        private ContextExtractor $contextExtractor,
        private ContextTraceBuilder $traceBuilder,
        private ?AgentFormatConfig $config = null,
        private IssueClassifier $classifier = new IssueClassifier(),
        private EnclosingScopeLocator $scopeLocator = new EnclosingScopeLocator(),
    ) {
    }

    /**
     * @return list<AgentIssue>
     */
    public function normalize(AnalysisResult $analysisResult): array
    {
        return $this->normalizeRaw(
            $analysisResult->getFileSpecificErrors(),
            $analysisResult->getNotFileSpecificErrors(),
        );
    }

    /**
     * @param list<object> $fileSpecificErrors
     * @param list<object|string> $notFileSpecificErrors
     * @return list<AgentIssue>
     */
    public function normalizeRaw(array $fileSpecificErrors, array $notFileSpecificErrors = []): array
    {
        $issues = [];

        // Texts are redacted before anything is read from them, so that no type, name, summary or id shows what the message hides.
        $redactor = $this->contextExtractor->redactor();

        foreach ($fileSpecificErrors as $index => $error) {
            $file = $this->getString($error, 'getFile', 'unknown.php');
            $filePath = $this->getNullableString($error, 'getFilePath') ?? $file;
            $traitFilePath = $this->getNullableString($error, 'getTraitFilePath');
            // Inside a trait getFilePath() names the using class, but the line and the code to change are in the trait.
            $sourcePath = $traitFilePath ?? $filePath;
            $line = max(1, $this->getInt($error, 'getLine', 1));
            $nodeLine = $this->getNullableInt($error, 'getNodeLine');
            $nodeType = $this->getNullableString($error, 'getNodeType');
            $nodeType = $nodeType !== null ? $redactor->redact($nodeType) : null;
            $message = $redactor->redact($this->getString($error, 'getMessage', 'Unknown PHPStan error.'));
            $ruleIdentifier = $this->getNullableString($error, 'getIdentifier');
            $tip = $this->getNullableString($error, 'getTip');
            $tip = $tip !== null ? $redactor->redact(PhpstanTipHints::stripFormatting($tip)) : null;
            $metadata = $this->getArray($error, 'getMetadata');
            array_walk_recursive($metadata, static function (mixed &$value) use ($redactor): void {
                if (is_string($value)) {
                    $value = $redactor->redact($value);
                }
            });

            $location = new FileLocation($sourcePath, $line);
            $nodeLocation = $nodeLine !== null && $nodeLine !== $line ? new FileLocation($sourcePath, max(1, $nodeLine)) : null;
            $traitUserFile = $traitFilePath !== null && $traitFilePath !== $filePath ? $filePath : null;
            $symbolContext = $this->extractSymbolContext($message, $ruleIdentifier, $tip, $metadata);
            $kind = $this->classifier->classify($ruleIdentifier, $message, $symbolContext->expectedType, $symbolContext->inferredType);

            $issues[] = new AgentIssue(
                id: $this->issueId($file, $line, $message, $index),
                message: $message,
                ruleIdentifier: $ruleIdentifier,
                location: $location,
                symbolContext: $symbolContext,
                snippet: $this->contextExtractor->extractSnippet($sourcePath, $line),
                contextTrace: $this->traceBuilder->build($location, $symbolContext, $ruleIdentifier, $kind, $nodeLocation, $nodeType, $traitUserFile, $tip),
                fixHint: $this->classifier->hint($kind),
                secondaryLocations: $nodeLocation !== null ? [$nodeLocation] : [],
                fixable: OptionalGetter::call($error, 'isFixable') === true,
                ignorable: OptionalGetter::call($error, 'canBeIgnored') !== false,
                exposeDocblock: $this->config?->includeDocblock === true,
                exposeRelatedDefinition: $this->config?->includeRelatedDefinition === true,
                tip: $tip !== null ? PhpstanTipHints::plainText($tip) : null,
                scope: $this->scopeLocator->locate($sourcePath, $line)?->map($redactor->redact(...)),
            );
        }

        foreach ($notFileSpecificErrors as $index => $error) {
            $message = $redactor->redact(is_string($error) ? $error : $this->getString($error, 'getMessage', 'General PHPStan error.'));
            $ruleIdentifier = is_string($error) ? null : $this->getNullableString($error, 'getIdentifier');
            $location = FileLocation::none();
            $symbolContext = $this->extractSymbolContext($message, $ruleIdentifier);
            $kind = $this->classifier->classify($ruleIdentifier, $message, $symbolContext->expectedType, $symbolContext->inferredType);

            $issues[] = new AgentIssue(
                id: $this->issueId(FileLocation::NO_FILE, 1, $message, $index + 10000),
                message: $message,
                ruleIdentifier: $ruleIdentifier,
                location: $location,
                symbolContext: $symbolContext,
                snippet: $this->contextExtractor->extractSnippet(FileLocation::NO_FILE, 1),
                contextTrace: $this->traceBuilder->build($location, $symbolContext, $ruleIdentifier, $kind),
                fixHint: $this->classifier->hint($kind),
                exposeDocblock: $this->config?->includeDocblock === true,
                exposeRelatedDefinition: $this->config?->includeRelatedDefinition === true,
            );
        }

        usort($issues, static fn (AgentIssue $a, AgentIssue $b): int =>
            [$a->location->file, $a->location->line, $a->message, $a->id] <=> [$b->location->file, $b->location->line, $b->message, $b->id]);

        return $issues;
    }

    /**
     * True when PHPStan stopped early. It then passes on nothing but the errors that stopped it.
     *
     * @param list<object> $fileSpecificErrors
     * @param list<object|string> $notFileSpecificErrors
     */
    public function isIncomplete(array $fileSpecificErrors, array $notFileSpecificErrors): bool
    {
        foreach ($fileSpecificErrors as $error) {
            if (OptionalGetter::call($error, 'hasNonIgnorableException') === true) {
                return true;
            }
        }

        foreach ($notFileSpecificErrors as $error) {
            $message = is_string($error) ? $error : $this->getString($error, 'getMessage', '');
            // An ignoreErrors entry that names no error is reported before any file is analysed.
            if (IssueClassifier::isCrash($message) || preg_match('/^Ignored error .+ is missing a message or an identifier\.$/s', $message) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $metadata
     */
    private function extractSymbolContext(string $message, ?string $ruleIdentifier, ?string $tip = null, array $metadata = []): SymbolContext
    {
        if (IssueClassifier::quotesIgnoredError($ruleIdentifier, $message)) {
            $message = '';
        }

        [$class, $property] = $this->extractPropertyContext($message);
        $method = $this->extractMethodName($message);
        $function = $this->extractFunctionName($message);
        $parameter = $this->extractParameterName($message);
        [$expectedType, $inferredType] = $this->extractTypes($message);
        $metadataSymbolContext = $this->extractMetadataSymbolContext($metadata);

        $class = $metadataSymbolContext['className'] ?? $this->extractMissingClass($message, $ruleIdentifier) ?? $class ?? $this->extractClassName($message);
        $property = $metadataSymbolContext['propertyName'] ?? $property;
        $method = $metadataSymbolContext['methodName'] ?? $method;
        $function = $metadataSymbolContext['functionName'] ?? $function;
        $parameter = $metadataSymbolContext['parameterName'] ?? $parameter;

        return new SymbolContext(
            className: $class,
            methodName: $method,
            propertyName: $property,
            functionName: $function,
            parameterName: $parameter,
            expectedType: $metadataSymbolContext['expectedType'] ?? $expectedType,
            inferredType: $metadataSymbolContext['inferredType'] ?? $inferredType,
            typeOrigin: $metadataSymbolContext['typeOrigin'] ?? $this->extractTypeOrigin($tip),
        );
    }

    /**
     * @param array<array-key, mixed> $metadata
     * @return array{
     *     className:?string,
     *     methodName:?string,
     *     propertyName:?string,
     *     functionName:?string,
     *     parameterName:?string,
     *     expectedType:?string,
     *     inferredType:?string,
     *     typeOrigin:?string
     * }
     */
    private function extractMetadataSymbolContext(array $metadata): array
    {
        $className = $this->findMetadataString($metadata, ['className', 'class', 'declaringClass', 'class_name']);
        $methodName = $this->findMetadataString($metadata, ['methodName', 'method', 'memberName', 'method_name']);
        $propertyName = $this->findMetadataString($metadata, ['propertyName', 'property', 'property_name']);
        $functionName = $this->findMetadataString($metadata, ['functionName', 'function', 'function_name']);
        $parameterName = $this->findMetadataString($metadata, ['parameterName', 'parameter', 'argumentName', 'argument', 'parameter_name']);
        $expectedType = $this->findMetadataString($metadata, ['expectedType', 'expected', 'acceptedType', 'targetType', 'expected_type']);
        $inferredType = $this->findMetadataString($metadata, ['inferredType', 'actualType', 'givenType', 'receivedType', 'valueType', 'inferred_type']);
        $typeOrigin = $this->findMetadataString($metadata, ['typeOrigin', 'origin', 'typeSource', 'source']);

        if ($className !== null && $methodName !== null && !str_contains($methodName, '::')) {
            $methodName = $className . '::' . ltrim($methodName, ':');
        }

        return [
            'className' => $className,
            'methodName' => $methodName,
            'propertyName' => $propertyName !== null ? ltrim($propertyName, '$') : null,
            'functionName' => $functionName,
            'parameterName' => $parameterName !== null ? ltrim($parameterName, '$') : null,
            'expectedType' => $expectedType,
            'inferredType' => $inferredType,
            'typeOrigin' => $typeOrigin,
        ];
    }

    /**
     * @param array<array-key, mixed> $metadata
     * @param list<string> $aliases
     */
    private function findMetadataString(array $metadata, array $aliases): ?string
    {
        foreach ($metadata as $key => $value) {
            if (is_string($key) && in_array($key, $aliases, true) && is_string($value) && trim($value) !== '') {
                return trim($value);
            }

            if (is_array($value)) {
                $nested = $this->findMetadataString($value, $aliases);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractPropertyContext(string $message): array
    {
        if (preg_match('/property\s+([\\\\\w]+)::\$([A-Za-z_][A-Za-z0-9_]*)/i', $message, $match) === 1) {
            return [$match[1], $match[2]];
        }

        if (preg_match('/cannot access property\s+\$([A-Za-z_][A-Za-z0-9_]*)\s+on\s+.+?(?:\.|$)/i', $message, $match) === 1) {
            return [null, $match[1]];
        }

        return [null, null];
    }

    /**
     * For unknown classes the missing one matters, not the class that uses it.
     */
    private function extractMissingClass(string $message, ?string $ruleIdentifier): ?string
    {
        if (preg_match('/\bunknown (?:class|interface|trait|enum)\s+([\\\\\w]+)/i', $message, $match) === 1) {
            return $match[1];
        }

        if ($ruleIdentifier === 'class.notFound' && preg_match('/\binvalid (?:return )?type\s+([\\\\\w]+)/i', $message, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private function extractClassName(string $message): ?string
    {
        // The lookbehind skips parameter names ("$class of method") and compound words ("object_or_class").
        if (
            preg_match('/(?<![$\w-])(?:class|trait|interface|enum)\s+([\\\\\w]+)/i', $message, $match) === 1
            && !in_array($match[1], self::NOT_A_SYMBOL, true)
        ) {
            return $match[1];
        }

        if (preg_match('/(?:method|property|constant)\s+([\\\\\w]+)(?:<[^()]*>)?::/i', $message, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private function extractMethodName(string $message): ?string
    {
        if (preg_match('/cannot call (?:static )?method\s+([A-Za-z_][A-Za-z0-9_]*)\(\)/i', $message, $match) === 1) {
            return $match[1];
        }

        if (preg_match('/(?<![$\w-])class\s+([\\\\\w]+) constructor\b/i', $message, $match) === 1) {
            return $match[1] . '::__construct';
        }

        if (preg_match('/(?:static\s+)?method\s+([\\\\\w]+)(?:<[^()]*>)?::([A-Za-z_][A-Za-z0-9_]*)\(\)/i', $message, $match) === 1) {
            return $match[1] . '::' . $match[2];
        }

        return null;
    }

    private function extractFunctionName(string $message): ?string
    {
        if (
            preg_match('/(?<![$\w-])(?<!anonymous )(?<!arrow )function\s+([\\\\\w]+)(\(\))?/i', $message, $match) === 1
            && (isset($match[2]) || !in_array($match[1], self::NOT_A_SYMBOL, true))
        ) {
            return $match[1];
        }

        return null;
    }

    private function extractParameterName(string $message): ?string
    {
        foreach ([
            '/parameter\s+#\d+\s+\$([A-Za-z_][A-Za-z0-9_]*)\b/i',
            '/has parameter\s+\$([A-Za-z_][A-Za-z0-9_]*)\b/i',
            '/parameter\s+\$([A-Za-z_][A-Za-z0-9_]*)\b/i',
        ] as $pattern) {
            if (preg_match($pattern, $message, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    /**
     * @return array{0: ?string, 1: ?string} expected and inferred type
     */
    private function extractTypes(string $message): array
    {
        if (preg_match('/\bexpects\s+(.+)\s+given(?:\.|$)/is', $message, $match) === 1) {
            $pair = $this->splitTopLevelTypePair(trim($match[1]));
            if ($pair !== null) {
                return [$this->normalizeExpectedTypeCandidate($pair[0]), $pair[1]];
            }
        }

        if (preg_match('/^binary operation ".+?" between (.+) and (.+) results in an error\.?$/is', $message, $match) === 1) {
            // Either operand can be the culprit; only a mixed operand identifies it without guessing.
            return [null, TypeStrings::mentionsMixed($match[1] . '|' . $match[2]) ? 'mixed' : null];
        }

        foreach (self::TYPE_PATTERNS as $pattern) {
            if (preg_match($pattern, $message, $match) === 1) {
                $expected = trim($match['expected'] ?? '');

                return [$expected !== '' ? $expected : null, trim($match['inferred'])];
            }
        }

        return [null, null];
    }

    private function normalizeExpectedTypeCandidate(string $candidate): string
    {
        $candidate = trim($candidate);
        if (preg_match('/\bto be\s+(.+)$/i', $candidate, $match) === 1) {
            return trim($match[1]);
        }

        return $candidate;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function splitTopLevelTypePair(string $candidate): ?array
    {
        $angleDepth = 0;
        $braceDepth = 0;
        $bracketDepth = 0;
        $parenthesisDepth = 0;
        $structure = TypeStrings::maskLiterals($candidate);
        $length = strlen($candidate);

        for ($i = 0; $i < $length; ++$i) {
            $character = $structure[$i];

            switch ($character) {
                case '<':
                    ++$angleDepth;
                    break;
                case '>':
                    $angleDepth = max(0, $angleDepth - 1);
                    break;
                case '{':
                    ++$braceDepth;
                    break;
                case '}':
                    $braceDepth = max(0, $braceDepth - 1);
                    break;
                case '[':
                    ++$bracketDepth;
                    break;
                case ']':
                    $bracketDepth = max(0, $bracketDepth - 1);
                    break;
                case '(':
                    ++$parenthesisDepth;
                    break;
                case ')':
                    $parenthesisDepth = max(0, $parenthesisDepth - 1);
                    break;
                case ',':
                    if ($angleDepth !== 0 || $braceDepth !== 0 || $bracketDepth !== 0 || $parenthesisDepth !== 0) {
                        break;
                    }

                    $expectedType = trim(substr($candidate, 0, $i));
                    $inferredType = trim(substr($candidate, $i + 1));

                    if ($expectedType !== '' && $inferredType !== '') {
                        return [$expectedType, $inferredType];
                    }

                    return null;
            }
        }

        return null;
    }

    private function extractTypeOrigin(?string $tip): ?string
    {
        if ($tip === null) {
            return null;
        }

        $normalizedTip = strtolower(PhpstanTipHints::stripFormatting($tip));

        return match (true) {
            str_contains($normalizedTip, PhpstanTipHints::PHPDOC_TYPE_ORIGIN_FRAGMENT) => 'phpdoc',
            str_contains($normalizedTip, PhpstanTipHints::RETURNED_VALUE_ORIGIN_FRAGMENT) => 'returned-value',
            default => null,
        };
    }

    private function issueId(string $file, int $line, string $message, int $index): string
    {
        return sha1($file . '|' . $line . '|' . $message . '|' . $index);
    }

    private function getString(object $object, string $method, string $default): string
    {
        if (!method_exists($object, $method)) {
            return $default;
        }

        $callable = [$object, $method];
        if (!is_callable($callable)) {
            return $default;
        }

        $value = $callable();

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function getInt(object $object, string $method, int $default): int
    {
        return $this->getNullableInt($object, $method) ?? $default;
    }

    private function getNullableString(object $object, string $method): ?string
    {
        if (!method_exists($object, $method)) {
            return null;
        }

        $callable = [$object, $method];
        if (!is_callable($callable)) {
            return null;
        }

        $value = $callable();

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function getNullableInt(object $object, string $method): ?int
    {
        if (!method_exists($object, $method)) {
            return null;
        }

        $callable = [$object, $method];
        if (!is_callable($callable)) {
            return null;
        }

        $value = $callable();

        return is_int($value) ? $value : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function getArray(object $object, string $method): array
    {
        if (!method_exists($object, $method)) {
            return [];
        }

        $callable = [$object, $method];
        if (!is_callable($callable)) {
            return [];
        }

        $value = $callable();

        return is_array($value) ? MetadataNormalizer::normalize($value) : [];
    }
}
