<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Fixture;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use RuntimeException;

/**
 * @implements Rule<FileNode>
 */
final class CrashingRule implements Rule
{
    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        throw new RuntimeException('This rule always crashes.');
    }
}
