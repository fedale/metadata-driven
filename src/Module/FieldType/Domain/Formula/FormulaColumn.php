<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula;

/**
 * A field a formula may read, as the SQL compiler needs it: its column, already quoted, and its
 * type. A moment (a date with a time, TIMESTAMPTZ) reads as its date in UTC.
 */
final readonly class FormulaColumn
{
    public function __construct(
        /** The quoted column: "price". */
        public string $sql,
        public FormulaType $type,
        public bool $moment = false,
    ) {
    }
}
