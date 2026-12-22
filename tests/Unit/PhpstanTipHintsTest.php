<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Tests\Unit;

use Voku\PhpstanAgentFormat\Support\PhpstanTipHints;
use Voku\PhpstanAgentFormat\Tests\Support\TestCase;

final class PhpstanTipHintsTest
{
    public static function run(): void
    {
        $tips = [
            // types stay as they are
            "Offset 'a' (array<int, string>) does not accept type array<string, int>." => "Offset 'a' (array<int, string>) does not accept type array<string, int>.",
            'Type list<Error> is not the same as array<int, class-string<Error>>.' => 'Type list<Error> is not the same as array<int, class-string<Error>>.',
            'Use int<0, max> instead.' => 'Use int<0, max> instead.',
            // console styles go
            'Set <fg=cyan>treatPhpDocTypesAsCertain: false</> in your <fg=cyan>%configurationFile%</>.' => 'Set treatPhpDocTypesAsCertain: false in your %configurationFile%.',
            '<fg=white;bg=red>Note:</fg=white;bg=red> <info>array<int, string></info> <options=bold>wins</>' => 'Note: array<int, string> wins',
        ];

        foreach ($tips as $tip => $expected) {
            TestCase::assertSame($expected, PhpstanTipHints::stripFormatting($tip), 'Only console styles must be removed from a tip.');
        }
    }
}
