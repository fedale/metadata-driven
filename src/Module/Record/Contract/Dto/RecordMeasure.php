<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

/**
 * A value computed on a field of many records (RecordFinderInterface::aggregate()): the sum and
 * the average of a number, the least and the greatest of a number or a date. Records with no
 * value are left out of it.
 */
final readonly class RecordMeasure
{
    public const array FUNCTIONS = ['sum', 'avg', 'min', 'max'];

    public function __construct(
        public string $function,
        public string $field,
    ) {
    }

    public function key(): string
    {
        return $this->function.'.'.$this->field;
    }
}
