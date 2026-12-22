<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Normalizer;

use PHPStan\Command\AnalysisResult;
use Voku\PhpstanAgentFormat\Context\ContextExtractor;
use Voku\PhpstanAgentFormat\Context\ContextTraceBuilder;
use Voku\PhpstanAgentFormat\Context\DocblockExtractor;
use Voku\PhpstanAgentFormat\Context\RelatedDefinitionExtractor;
use Voku\PhpstanAgentFormat\Config\AgentFormatConfig;
use Voku\PhpstanAgentFormat\Dto\AgentIssue;
use Voku\PhpstanAgentFormat\Dto\FileLocation;
use Voku\PhpstanAgentFormat\Dto\SymbolContext;
use Voku\PhpstanAgentFormat\Support\IssueClassifier;
use Voku\PhpstanAgentFormat\Support\MetadataNormalizer;
use Voku\PhpstanAgentFormat\Support\OptionalGetter;
use Voku\PhpstanAgentFormat\Support\PhpstanTipHints;

final readonly class IssueNormalizer
{
    /**
     * The inferred type ends the message. It can contain dots itself, as in array{a: int, ...}, float<0.0, 1.5> or 'a.b'.
     *
     * @var array<string, 1|2>
     */
    private const INFERRED_TYPE_PATTERNS = [
        '/should return\s+(.+?)\s+but returns\s+(.+?)(?: because the finally block .+)?\.?\s*$/is' => 2,
        '/cannot call method [A-Za-z_][A-Za-z0-9_]*\(\) on\s+(.+?)\.?\s*$/is' => 1,
        '/cannot access property \$[A-Za-z_][A-Za-z0-9_]* on\s+(.+?)\.?\s*$/is' => 1,
        '/offset\s+.+?\s+(?:does|might) not exist on\s+(.+?)\.?\s*$/is' => 1,
        '/does not accept(?: default value of type| value of type| value)?\s+(.+?)\.?\s*$/is' => 1,
        '/with type\s+(.+?)\s+is not subtype of(?: native)? type\s+.+?(?:\.|$)/i' => 1,
    ];

    /**
     * @var array<string, 1>
     */
    private const EXPECTED_TYPE_PATTERNS = [
        '/should return\s+(.+?)\s+but returns\s+.+?(?:\.|$)/i' => 1,
    ];

    public function __construct(
        private ContextExtractor $contextExtractor,
        private ContextTraceBuilder $traceBuilder,
        private ?AgentFormatConfig $config = null,
        private ?DocblockExtractor $docblockExtractor = null,
        private ?RelatedDefinitionExtractor $relatedDefinitionExtractor = null,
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
            basename($analysisResult->getProjectConfigFile() ?? PhpstanTipHints::DEFAULT_CONFIG_FILE),
        );
    }

    /**
     * @param list<object> $fileSpecificErrors
     * @param list<object|string> $notFileSpecificErrors
     * @return list<AgentIssue>
     */
    public function normalizeRaw(array $fileSpecificErrors, array $notFileSpecificErrors = [], string $configFile = PhpstanTipHints::DEFAULT_CONFIG_FILE): array
    {
        $issues = [];

        foreach ($fileSpecificErrors as $index => $error) {
            $file = $this->getString($error, 'getFile', FileLocation::UNKNOWN_FILE);
            // For an error in a trait, getFilePath() is the file of the class that uses it, while the line belongs to the trait.
            $analysedFilePath = $this->getNullableString($error, 'getFilePath') ?? $file;
            $traitFilePath = $this->getNullableString($error, 'getTraitFilePath');
            $filePath = $traitFilePath ?? $analysedFilePath;
            $line = max(1, $this->getInt($error, 'getLine', 1));
            $nodeLine = $this->getNullableInt($error, 'getNodeLine');
            $nodeType = $this->getNullableString($error, 'getNodeType');
            $message = $this->getString($error, 'getMessage', 'Unknown PHPStan error.');
            $ruleIdentifier = $this->getNullableString($error, 'getIdentifier');
            $tip = $this->getNullableString($error, 'getTip');
            $tip = $tip !== null ? PhpstanTipHints::withConfigFile($tip, $configFile) : null;
            $metadata = $this->getArray($error, 'getMetadata');
            $fixable = $this->getBool($error, 'isFixable');

            $location = new FileLocation($filePath, $line);
            $nodeLocation = $nodeLine !== null && $nodeLine !== $line ? new FileLocation($filePath, $this->normalizeLineNumber($nodeLine)) : null;
            $traitContext = $traitFilePath !== null ? $this->traitContext($file, $analysedFilePath, $traitFilePath) : null;
            $symbolContext = $this->extractSymbolContext($message, $ruleIdentifier, $tip, $metadata);
            $snippet = $this->contextExtractor->extractSnippet($filePath, $line);
            $fixHint = IssueClassifier::fixHint($message, $ruleIdentifier, $symbolContext);
            $docblock = $this->config?->includeDocblock === true ? $this->docblockExtractor?->extract($filePath, $line) : null;
            $relatedDefinition = $this->config?->includeRelatedDefinition === true ? $this->relatedDefinitionExtractor?->extract($filePath, $line, $symbolContext) : null;

            $issues[] = new AgentIssue(
                id: $this->issueId($file, $line, $message, $index),
                message: $message,
                ruleIdentifier: $ruleIdentifier,
                location: $location,
                symbolContext: $symbolContext,
                snippet: $snippet,
                contextTrace: $this->traceBuilder->build($location, $symbolContext, $ruleIdentifier, $message, $nodeLocation, $nodeType, $traitContext, $tip),
                fixHint: $fixHint,
                secondaryLocations: $this->extractSecondaryLocations($location, $nodeLocation),
                fixable: $fixable,
                exposeDocblock: $this->config?->includeDocblock === true,
                docblock: $docblock,
                exposeRelatedDefinition: $this->config?->includeRelatedDefinition === true,
                relatedDefinition: $relatedDefinition,
                ignorable: OptionalGetter::call($error, 'canBeIgnored') !== false,
                traitUser: $this->traitUser($file),
            );
        }

        foreach ($notFileSpecificErrors as $index => $error) {
            $message = is_string($error) ? $error : $this->getString($error, 'getMessage', 'General PHPStan error.');
            $ruleIdentifier = is_string($error) ? null : $this->getNullableString($error, 'getIdentifier');
            $location = new FileLocation(FileLocation::UNKNOWN_FILE, 1);
            $symbolContext = $this->extractSymbolContext($message, $ruleIdentifier);

            $issues[] = new AgentIssue(
                id: $this->issueId(FileLocation::UNKNOWN_FILE, 1, $message, $index + 10000),
                message: $message,
                ruleIdentifier: $ruleIdentifier,
                location: $location,
                symbolContext: $symbolContext,
                snippet: $this->contextExtractor->extractSnippet(FileLocation::UNKNOWN_FILE, 1),
                contextTrace: $this->traceBuilder->build($location, $symbolContext, $ruleIdentifier, $message),
                fixHint: IssueClassifier::fixHint($message, $ruleIdentifier, $symbolContext),
                exposeDocblock: $this->config?->includeDocblock === true,
                docblock: null,
                exposeRelatedDefinition: $this->config?->includeRelatedDefinition === true,
                relatedDefinition: null,
            );
        }

        usort($issues, static fn (AgentIssue $a, AgentIssue $b): int => $a->id <=> $b->id);

        return $issues;
    }

    /**
     * PHPStan leaves all other errors out of the result when it crashed, could not parse or resolve a file, or found an
     * invalid ignoreErrors entry.
     *
     * @param list<object> $fileSpecificErrors
     * @param list<object|string> $notFileSpecificErrors
     */
    public function isIncomplete(array $fileSpecificErrors, array $notFileSpecificErrors): bool
    {
        foreach ($fileSpecificErrors as $error) {
            if ($this->getBool($error, 'hasNonIgnorableException')) {
                return true;
            }
        }

        foreach ($notFileSpecificErrors as $error) {
            $message = is_string($error) ? $error : $this->getString($error, 'getMessage', '');
            if (IssueClassifier::isCrashMessage($message) || IssueClassifier::isInvalidIgnoreEntry($message)) {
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
        if (IssueClassifier::isIgnoreIssue($message, $ruleIdentifier)) {
            $message = '';
        }

        [$class, $property] = $this->extractPropertyContext($message);
        $method = $this->extractMethodName($message);
        $function = $this->extractFunctionName($message);
        $parameter = $this->extractParameterName($message);
        $expectedAndInferredTypes = $this->extractExpectedAndInferredTypes($message);
        $metadataSymbolContext = $this->extractMetadataSymbolContext($metadata);

        $class = $metadataSymbolContext['className'] ?? $class ?? $this->extractClassName($message);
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
            expectedType: $metadataSymbolContext['expectedType'] ?? $this->extractExpectedType($message, $expectedAndInferredTypes),
            inferredType: $metadataSymbolContext['inferredType'] ?? $this->extractInferredType($message, $expectedAndInferredTypes),
            typeOrigin: $metadataSymbolContext['typeOrigin'] ?? $this->extractTypeOrigin($ruleIdentifier, $tip),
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

    private function extractClassName(string $message): ?string
    {
        if (preg_match('/(?:class|trait)\s+([\\\\\w]+)/i', $message, $match) === 1) {
            return $match[1];
        }

        if (preg_match('/(?:method|property)\s+([\\\\\w]+)::/i', $message, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private function extractMethodName(string $message): ?string
    {
        if (preg_match('/cannot call method\s+([A-Za-z_][A-Za-z0-9_]*)\(\)/i', $message, $match) === 1) {
            return $match[1];
        }

        if (preg_match('/(?:static\s+)?method\s+([\\\\\w]+::[A-Za-z_][A-Za-z0-9_]*)\(\)/i', $message, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private function extractFunctionName(string $message): ?string
    {
        if (preg_match('/function\s+([\\\\\w]+)(?:\(\))?/i', $message, $match) === 1) {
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
     * @param array{0: string, 1: string}|null $expectedAndInferredTypes
     */
    private function extractExpectedType(string $message, ?array $expectedAndInferredTypes = null): ?string
    {
        if ($expectedAndInferredTypes !== null) {
            return $expectedAndInferredTypes[0];
        }

        foreach (self::EXPECTED_TYPE_PATTERNS as $pattern => $index) {
            if (preg_match($pattern, $message, $match) !== 1) {
                continue;
            }

            $type = $this->normalizeExpectedTypeCandidate($match[$index]);
            if ($type !== '') {
                return $type;
            }
        }

        return null;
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
     * @param array{0: string, 1: string}|null $expectedAndInferredTypes
     */
    private function extractInferredType(string $message, ?array $expectedAndInferredTypes = null): ?string
    {
        if ($expectedAndInferredTypes !== null) {
            return $expectedAndInferredTypes[1];
        }

        foreach (self::INFERRED_TYPE_PATTERNS as $pattern => $index) {
            if (preg_match($pattern, $message, $match) !== 1) {
                continue;
            }

            if (!isset($match[$index])) {
                continue;
            }

            $type = trim($match[$index]);
            if ($type !== '') {
                return $type;
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function extractExpectedAndInferredTypes(string $message): ?array
    {
        foreach ([
            '/expects\s+(.+?)\s+given(?:\.|$)/i',
        ] as $pattern) {
            if (preg_match($pattern, $message, $match) !== 1) {
                continue;
            }

            $pair = $this->splitTopLevelTypePair(trim($match[1]));
            if ($pair !== null) {
                return [$this->normalizeExpectedTypeCandidate($pair[0]), $pair[1]];
            }
        }

        return null;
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
        $length = strlen($candidate);

        for ($i = 0; $i < $length; ++$i) {
            $character = $candidate[$i];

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

    private function extractTypeOrigin(?string $ruleIdentifier, ?string $tip): ?string
    {
        if ($tip === null) {
            return $ruleIdentifier;
        }

        $normalizedTip = strtolower(PhpstanTipHints::stripFormatting($tip));
        if (str_contains($normalizedTip, PhpstanTipHints::PHPDOC_TYPE_ORIGIN_FRAGMENT)) {
            return 'phpdoc';
        }

        if (str_contains($normalizedTip, PhpstanTipHints::RETURNED_VALUE_ORIGIN_FRAGMENT)) {
            return 'returned-value';
        }

        return $ruleIdentifier;
    }

    /**
     * Names the class or file that uses the trait. There is no line to give: the reported line is a line of the trait.
     */
    private function traitContext(string $file, string $analysedFilePath, string $traitFilePath): ?string
    {
        $labelStart = $traitFilePath . ' (in context of ';
        $class = str_starts_with($file, $labelStart) ? substr($file, strlen($labelStart), -1) : null;
        $path = $analysedFilePath !== $traitFilePath && !str_starts_with($analysedFilePath, $labelStart) ? $analysedFilePath : null;

        if ($class === null && $path === null) {
            return null;
        }

        if ($class !== null && $path !== null) {
            return sprintf('Reported while analysing %s (%s).', $class, $path);
        }

        return sprintf('Reported while analysing %s.', $class ?? $path);
    }

    /**
     * PHPStan names the class in the file of the error: "/path/T.php (in context of class Foo)".
     */
    private function traitUser(string $file): ?string
    {
        return preg_match('/ \(in context of (?:class )?(.+)\)$/', $file, $match) === 1 ? $match[1] : null;
    }

    private function issueId(string $file, int $line, string $message, int $index): string
    {
        return sha1($file . '|' . $line . '|' . $message . '|' . $index);
    }

    private function normalizeLineNumber(int $line): int
    {
        return max(1, $line);
    }

    /**
     * @return list<FileLocation>
     */
    private function extractSecondaryLocations(FileLocation $primaryLocation, ?FileLocation ...$candidates): array
    {
        $secondaryLocations = [];
        $seen = [$primaryLocation->file . ':' . $primaryLocation->line => true];

        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }

            $key = $candidate->file . ':' . $candidate->line;
            if (isset($seen[$key])) {
                continue;
            }

            $secondaryLocations[] = $candidate;
            $seen[$key] = true;
        }

        return $secondaryLocations;
    }

    private function getString(object $object, string $method, string $default): string
    {
        return $this->getNullableString($object, $method) ?? $default;
    }

    private function getBool(object $object, string $method): bool
    {
        return OptionalGetter::call($object, $method) === true;
    }

    private function getInt(object $object, string $method, int $default): int
    {
        return $this->getNullableInt($object, $method) ?? $default;
    }

    private function getNullableString(object $object, string $method): ?string
    {
        $value = OptionalGetter::call($object, $method);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function getNullableInt(object $object, string $method): ?int
    {
        $value = OptionalGetter::call($object, $method);

        return is_int($value) ? $value : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function getArray(object $object, string $method): array
    {
        $value = OptionalGetter::call($object, $method);

        return is_array($value) ? MetadataNormalizer::normalize($value) : [];
    }
}
