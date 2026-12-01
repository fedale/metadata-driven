<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula;

/**
 * The type of a formula's value, and of each part of it (docs/internal/computed-fields-plan.md).
 */
enum FormulaType: string
{
    case Number = 'number';
    case Text = 'text';
    case Boolean = 'boolean';
    case Date = 'date';

    /** The `null` literal: it fits any type. */
    case Null = 'null';

    /** Whether a value of this type fits where one of $other is expected. */
    public function fits(self $other): bool
    {
        return $this === $other || self::Null === $this || self::Null === $other;
    }
}
