<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Dto;

final readonly class AgentIssue
{
    /**
     * @param list<FileLocation> $secondaryLocations
     */
    public function __construct(
        public string $id,
        public string $message,
        public ?string $ruleIdentifier,
        public FileLocation $location,
        public SymbolContext $symbolContext,
        public CodeSnippet $snippet,
        public ContextTrace $contextTrace,
        public FixHint $fixHint,
        public array $secondaryLocations = [],
        public bool $exposeDocblock = false,
        public ?string $docblock = null,
        public bool $exposeRelatedDefinition = false,
        public ?RelatedDefinition $relatedDefinition = null,
        public bool $fixable = false,
        public ?string $tip = null,
        public ?EnclosingScope $scope = null,
        public bool $ignorable = true,
    ) {
    }

    /**
     * False for errors without a file, such as invalid configuration. Their location is only a placeholder.
     */
    public function hasFile(): bool
    {
        return !$this->location->isPlaceholder;
    }

    /**
     * @return array{
     *     id: string,
     *     message: string,
     *     ruleIdentifier: ?string,
     *     location: array{file: string, line: int},
     *     symbolContext: array{className: ?string, methodName: ?string, propertyName: ?string, functionName: ?string, parameterName: ?string, expectedType: ?string, inferredType: ?string, typeOrigin: ?string},
     *     snippet: array{startLine: int, highlightLine: int, lines: list<string>},
     *     contextTrace: array{hops: list<array{kind:string,location: array{file: string, line: int}, summary: string, symbol: ?string, ruleIdentifier: ?string}>},
     *     rootCauseSummary: string,
     *     repairStrategySummary: string,
     *     secondaryLocations: list<array{file: string, line: int}>,
     *     tip?: string,
     *     scope?: array{symbol:string,startLine:int,endLine:int},
     *     fixable?: bool,
     *     ignorable?: false,
     *     docblock?: ?string,
     *     relatedDefinition?: array{file:string,line:int,endLine:int|null,symbol:string,kind:string,snippet:list<string>,attributes:list<string>,relation:string}|null
     * }
     */
    public function toArray(): array
    {
        $secondaryLocations = [];
        foreach ($this->secondaryLocations as $location) {
            $secondaryLocations[] = $location->toArray();
        }

        $result = [
            'id' => $this->id,
            'message' => $this->message,
            'ruleIdentifier' => $this->ruleIdentifier,
            'location' => $this->location->toArray(),
            'symbolContext' => $this->symbolContext->toArray(),
            'snippet' => $this->snippet->toArray(),
            'contextTrace' => $this->contextTrace->toArray(),
            'rootCauseSummary' => $this->fixHint->rootCauseSummary,
            'repairStrategySummary' => $this->fixHint->repairStrategySummary,
            'secondaryLocations' => $secondaryLocations,
        ];

        if ($this->tip !== null) {
            $result['tip'] = $this->tip;
        }

        if ($this->scope !== null) {
            $result['scope'] = $this->scope->toArray();
        }

        if ($this->fixable) {
            $result['fixable'] = true;
        }

        if (!$this->ignorable) {
            $result['ignorable'] = false;
        }

        if ($this->exposeDocblock) {
            $result['docblock'] = $this->docblock;
        }
        if ($this->exposeRelatedDefinition) {
            $result['relatedDefinition'] = $this->relatedDefinition?->toArray();
        }

        return $result;
    }

    /**
     * @return array{message: string, ruleIdentifier: ?string, location: array{file: string, line: int}, tip?: string, fixable?: bool, ignorable?: false}
     */
    public function toBriefArray(): array
    {
        $result = [
            'message' => $this->message,
            'ruleIdentifier' => $this->ruleIdentifier,
            'location' => $this->location->toArray(),
        ];

        if ($this->tip !== null) {
            $result['tip'] = $this->tip;
        }

        if ($this->fixable) {
            $result['fixable'] = true;
        }

        if (!$this->ignorable) {
            $result['ignorable'] = false;
        }

        return $result;
    }

    /**
     * @param list<FileLocation> $secondaryLocations
     */
    public function withSecondaryLocations(array $secondaryLocations): self
    {
        return $this->copy($this->snippet, $secondaryLocations, $this->docblock, $this->relatedDefinition);
    }

    public function withExtractedContext(?string $docblock, ?RelatedDefinition $relatedDefinition): self
    {
        return $this->copy($this->snippet, $this->secondaryLocations, $docblock, $relatedDefinition);
    }

    public function withoutExtractedContext(): self
    {
        return $this->withExtractedContext(null, null);
    }

    public function withSnippet(CodeSnippet $snippet): self
    {
        return $this->copy($snippet, $this->secondaryLocations, $this->docblock, $this->relatedDefinition);
    }

    /**
     * @param list<FileLocation> $secondaryLocations
     */
    private function copy(CodeSnippet $snippet, array $secondaryLocations, ?string $docblock, ?RelatedDefinition $relatedDefinition): self
    {
        return new self(
            id: $this->id,
            message: $this->message,
            ruleIdentifier: $this->ruleIdentifier,
            location: $this->location,
            symbolContext: $this->symbolContext,
            snippet: $snippet,
            contextTrace: $this->contextTrace,
            fixHint: $this->fixHint,
            secondaryLocations: $secondaryLocations,
            exposeDocblock: $this->exposeDocblock,
            docblock: $docblock,
            exposeRelatedDefinition: $this->exposeRelatedDefinition,
            relatedDefinition: $relatedDefinition,
            fixable: $this->fixable,
            tip: $this->tip,
            scope: $this->scope,
            ignorable: $this->ignorable,
        );
    }
}
