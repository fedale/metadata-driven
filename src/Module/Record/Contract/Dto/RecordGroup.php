<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

/**
 * Records counted and measured together (RecordFinderInterface::aggregate()).
 */
final readonly class RecordGroup
{
    /**
     * @param string|int|bool|null           $value  what they share: the field's value (a relation's id, a
     *                                               select's key) or the period; null for none
     * @param array<string, string|int|null> $values by the measure's key: a whole number as an int, one with
     *                                               decimals as a string, a date Y-m-d, a date and time ISO 8601;
     *                                               null when no record has a value
     */
    public function __construct(
        public string|int|bool|null $value,
        public int $count,
        public array $values,
    ) {
    }
}
