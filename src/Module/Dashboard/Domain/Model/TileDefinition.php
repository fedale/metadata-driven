<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * A tile of a dashboard, on the records of one object.
 */
final readonly class TileDefinition
{
    /**
     * @param list<TileFilter> $filters
     * @param int              $width   the columns it takes, of twelve
     * @param list<TileValue>  $values  number: the one shown; table: a column each; records: none
     * @param string|null      $groupBy table: the field each row is a value of
     * @param string|null      $period  table: the period, for a date; null: the default one
     * @param list<string>     $fields  records: a column each
     * @param string|null      $sort    table: group, count or a value's key; records: a field or
     *                                  "id"; null: the default order of the type
     * @param int              $limit   the most rows
     */
    public function __construct(
        public TileType $type,
        public string $label,
        public string $object,
        public array $filters,
        public int $width,
        public array $values = [],
        public ?string $groupBy = null,
        public ?string $period = null,
        public array $fields = [],
        public ?string $sort = null,
        public bool $descending = false,
        public int $limit = 10,
    ) {
    }

    /**
     * Every field the tile names, "id" left out.
     *
     * @return list<string>
     */
    public function fieldNames(): array
    {
        $names = [
            ...array_map(static fn (TileFilter $filter): string => $filter->field, $this->filters),
            ...array_map(static fn (TileValue $value): ?string => $value->field, $this->values),
            $this->groupBy,
            ...$this->fields,
            TileType::Records === $this->type ? $this->sort : null,
        ];

        return array_values(array_unique(array_filter($names, static fn (?string $name): bool => null !== $name && 'id' !== $name)));
    }
}
