<?php

declare(strict_types=1);

namespace Voku\PhpstanAgentFormat\Classification;

/**
 * Stable root-cause categories. The string values are part of the report contract.
 */
final class IssueKind
{
    public const SYNTAX_ERROR = 'syntax-error';
    public const INTERNAL_ERROR = 'phpstan-internal-error';
    public const UNKNOWN_CLASS = 'unknown-class';
    public const UNTYPED_MIXED = 'untyped-mixed-value';
    public const NULLABLE = 'nullable-propagation';
    public const MISSING_TYPE = 'missing-type-declaration';
    public const VALUE_RANGE = 'value-range-mismatch';
    public const GENERIC_DRIFT = 'generic-template-drift';
    public const SHAPE_DRIFT = 'array-shape-drift';
    public const UNDEFINED_MEMBER = 'undefined-member-from-inferred-type';
    public const INVALID_OFFSET = 'invalid-offset-access';
    public const REDUNDANT_CONDITION = 'redundant-condition';
    public const INCOMPATIBLE_OVERRIDE = 'incompatible-override';
    public const EXTRA_ARGUMENTS = 'extra-arguments';
    public const STALE_IGNORE = 'stale-ignore-noise';
    public const IGNORE_COUNT = 'ignore-count-mismatch';

    /** No specific category: the PHPStan message is the only trustworthy guidance. */
    public const OTHER = 'same-rule-same-symbol';

    /** While one of these is open, other findings may be missing or misleading. */
    public const BLOCKING = [self::SYNTAX_ERROR, self::INTERNAL_ERROR, self::UNKNOWN_CLASS];
}
