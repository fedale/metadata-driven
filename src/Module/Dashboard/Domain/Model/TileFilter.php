<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * A test the records of a tile pass. A text value naming a variable ("$TODAY") stands for the
 * variable's value as the tile is read; with the operator PERIOD the value is a PeriodPreset, whose
 * days are those of the moment and of the reader's zone.
 */
final readonly class TileFilter
{
    /** An operator of the tiles alone, next to those of the records' search. */
    public const string PERIOD = 'period';

    /**
     * @param string                                                 $field a FieldPath
     * @param string|int|float|bool|list<string|int|float|bool>|null $value null for the operators without one
     */
    public function __construct(
        public string $field,
        public string $operator,
        public string|int|float|bool|array|null $value,
    ) {
    }

    /**
     * The variable a value names, without its "$"; null for a value of its own ("$5").
     */
    public static function variable(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^\$([A-Z][A-Z0-9_]*(?:\.[a-z][a-z0-9_]*)*)$/', $value, $parts) ? $parts[1] : null;
    }

    /**
     * @return list<string> the variables the value names
     */
    public function variables(): array
    {
        return array_values(array_filter(array_map(self::variable(...), \is_array($this->value) ? $this->value : [$this->value])));
    }
}
