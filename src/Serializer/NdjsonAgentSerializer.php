<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Serializer;

use Voku\PhpstanAgentFormat\Contract\AgentSerializerInterface;
use Voku\PhpstanAgentFormat\Dto\PresentationResult;

final class NdjsonAgentSerializer implements AgentSerializerInterface
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES;

    public function serialize(PresentationResult $presentation): string
    {
        $lines = [];
        $root = $presentation->toArray();

        $summary = [
            'tool' => $root['tool'],
            'phpstanVersion' => $root['phpstanVersion'],
            'summary' => $root['summary'],
        ];
        if (isset($root['omittedFiles'], $root['nextStep'])) {
            $summary['omittedFiles'] = $root['omittedFiles'];
            $summary['nextStep'] = $root['nextStep'];
        }
        $lines[] = json_encode($summary, self::JSON_FLAGS);

        foreach ($root['clusters'] as $cluster) {
            $lines[] = json_encode(['cluster' => $cluster], self::JSON_FLAGS);
        }

        foreach ($root['notices'] ?? [] as $notice) {
            $lines[] = json_encode(['notice' => $notice], self::JSON_FLAGS);
        }

        return implode("\n", $lines) . "\n";
    }
}
