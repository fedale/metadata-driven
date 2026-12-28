<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * The board of a grid view: its records in a lane per value of a field, next to the table.
 */
final readonly class GridBoardDto
{
    /** The field types whose values make the lanes: a fixed list, in an order. */
    public const array GROUP_TYPES = ['select', 'status'];
    /** The field types that tell the amounts of a total apart: never added up across their values. */
    public const array TOTAL_BY_TYPES = ['currency', 'select'];
    /** Each lane is read on its own: a query each. */
    public const int MAX_LANES = 20;

    /**
     * @param string      $groupBy    the field whose values are the lanes
     * @param string|null $title      the key of the column that heads a card; null: the first one
     * @param string|null $totalField the number totalled in each lane; null: no totals
     * @param string|null $totalBy    the field a lane has a total for each value of (a currency)
     * @param bool|null   $isDefault  whether the grid opens as a board, not as a table; null: the view
     *                                does not say, the settings of the object's grids do
     */
    public function __construct(
        public string $groupBy,
        public ?string $title = null,
        public ?string $totalField = null,
        public ?string $totalBy = null,
        public ?bool $isDefault = null,
    ) {
    }

    /**
     * @param mixed $definition as compiled by GridViewCompiler; null for a view without a board
     */
    public static function fromCompiled(mixed $definition): ?self
    {
        if (!\is_array($definition) || !\is_string($definition['groupBy'] ?? null)) {
            return null;
        }
        $text = static fn (string $key): ?string => \is_string($definition[$key] ?? null) ? $definition[$key] : null;

        return new self($definition['groupBy'], $text('title'), $text('totalField'), $text('totalBy'), match ($definition['opensAs'] ?? null) {
            'board' => true,
            'table' => false,
            // Compiled before "opensAs": a view that said nothing was kept as false.
            default => true === ($definition['default'] ?? null) ? true : null,
        });
    }

    /**
     * Whether it reads a field: for its lanes or its totals (its title is a column of the grid).
     */
    public function uses(string $field): bool
    {
        return \in_array($field, [$this->groupBy, $this->totalField, $this->totalBy], true);
    }
}
