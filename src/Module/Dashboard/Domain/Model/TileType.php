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
    /** One value for each value of a field, as bars. */
    case Bar = 'bar';
    /** One value along the periods of a date. */
    case Line = 'line';
    /** The parts of a whole. */
    case Pie = 'pie';

    /** The columns of twelve a tile takes when it does not say. */
    public function defaultWidth(): int
    {
        return self::Number === $this ? 3 : 6;
    }

    public function isChart(): bool
    {
        return \in_array($this, [self::Bar, self::Line, self::Pie], true);
    }

    /** The rows, the bars, the points or the slices when the tile does not say. */
    public function defaultLimit(): int
    {
        return match ($this) {
            self::Bar, self::Line => 12,
            self::Pie => 6,
            default => 10,
        };
    }

    /** The most of them: a slice needs a color told from the others', a bar its room. */
    public function maxLimit(): int
    {
        return match ($this) {
            self::Bar => 50,
            self::Pie => 8,
            default => 100,
        };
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
            self::Bar => ['group_by', 'period', 'split_by', 'value', 'sort', 'limit'],
            // A line goes by its dates, a pie by its slices, the largest first.
            self::Line => ['group_by', 'period', 'split_by', 'value', 'limit'],
            self::Pie => ['group_by', 'period', 'value', 'limit'],
        };
    }
}
