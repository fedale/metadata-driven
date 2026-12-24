<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

enum TileType: string
{
    /** One number: how many records, or the sum and the like of a field. */
    case Number = 'number';
    /** The records counted and measured for each value of a field. */
    case Table = 'table';
    /** Some of the records, with some of their fields. */
    case Records = 'records';

    /** The columns of twelve a tile takes when it does not say. */
    public function defaultWidth(): int
    {
        return self::Number === $this ? 3 : 6;
    }

    /**
     * The keys of a tile of this type, besides those every tile takes.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return match ($this) {
            self::Number => ['value'],
            self::Table => ['group_by', 'period', 'values', 'sort', 'limit'],
            self::Records => ['fields', 'sort', 'limit'],
        };
    }
}
