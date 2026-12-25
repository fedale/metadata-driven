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
     * @param list<TileValue>  $values  number and charts: the one shown; table: a column each; records: none
     * @param string|null      $groupBy table and charts: the field each row, bar, point or slice is a
     *                                  value of (FieldPath)
     * @param string|null      $period  table and charts: the period, for a date; null: the default one
     * @param list<string>     $fields  records: a column each
     * @param string|null      $sort    table and bars: group, count or a value's key; records: a field or
     *                                  "id"; null: the default order of the type
     * @param int              $limit   the most rows, bars, points or slices
     * @param string|null      $splitBy bars and lines: the field whose values are a series each (FieldPath)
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
        public ?string $splitBy = null,
    ) {
    }

    public function labelled(string $label): self
    {
        return new self($this->type, $label, $this->object, $this->filters, $this->width, $this->values, $this->groupBy, $this->period, $this->fields, $this->sort, $this->descending, $this->limit, $this->splitBy);
    }

    public function limitedTo(int $limit): self
    {
        return new self($this->type, $this->label, $this->object, $this->filters, $this->width, $this->values, $this->groupBy, $this->period, $this->fields, $this->sort, $this->descending, $limit, $this->splitBy);
    }

    /**
     * Every field the tile names, "id" left out. Those of related records are named by the filters
     * and by what the records are grouped and split on only.
     *
     * @return list<FieldPath>
     */
    public function paths(): array
    {
        $own = [
            ...array_map(static fn (TileValue $value): ?string => $value->field, $this->values),
            ...$this->fields,
            TileType::Records === $this->type ? $this->sort : null,
        ];
        $paths = [
            ...array_map(static fn (TileFilter $filter): FieldPath => FieldPath::parse($filter->field), $this->filters),
            ...array_map(static fn (string $name): FieldPath => new FieldPath($name), array_filter($own, is_string(...))),
            ...array_map(FieldPath::parse(...), array_values(array_filter([$this->groupBy, $this->splitBy], is_string(...)))),
        ];

        return array_values(array_unique(array_filter($paths, static fn (FieldPath $path): bool => null !== $path->via || 'id' !== $path->field), \SORT_REGULAR));
    }
}
