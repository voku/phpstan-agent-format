<?php

function ignoreCountFixture(bool $first): int
{
    if ($first) {
        return 'one';
    }

    return 'two';
}

function ignoreLineFixture(): int
{
    return 1; // @phpstan-ignore-line
}

function ignoreIdentifierFixture(): int
{
    return 1; // @phpstan-ignore return.type (not needed)
}

function ignoreWithoutCommentFixture(): int
{
    return 'x'; // @phpstan-ignore return.type
}
