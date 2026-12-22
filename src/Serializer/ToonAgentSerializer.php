<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use HelgeSverre\Toon\Toon;
use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;

final readonly class ToonAgentSerializer implements AgentSerializerInterface
{
    public function __construct(private LeanReport $leanReport = new LeanReport())
    {
    }

    public function serialize(PresentationResult $presentation): string
    {
        return Toon::encode($this->leanReport->build($presentation));
    }
}
