<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;

final class SerializerFactory
{
    public static function forMode(string $mode): AgentSerializerInterface
    {
        return match ($mode) {
            'agentToon' => new ToonAgentSerializer(),
            'agentNdjson' => new NdjsonAgentSerializer(),
            'agentMarkdown' => new MarkdownAgentSerializer(),
            'agentCompact' => new CompactTextAgentSerializer(),
            default => new JsonAgentSerializer(),
        };
    }
}
