<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * The compiled definition of a grid view: which columns the record grid shows, in order,
 * its initial sort, its page size, its board and the settings it decides itself.
 */
final readonly class GridViewDto
{
    /** The columns every table has, to sort on whether or not the grid shows them. */
    public const array SYSTEM_SORT_COLUMNS = ['created_at', 'updated_at'];
    public const int DEFAULT_PAGE_SIZE = 25;
    public const int MAX_PAGE_SIZE = 500;
    public const int MAX_LABEL_LENGTH = 100;
    public const int MAX_PRIORITY = 100;
    public const int MAX_TEMPLATE_LENGTH = 200;

    /**
     * @param list<GridColumnDto>            $columns
     * @param array<string, 'asc'|'desc'>    $sort     column key (or created_at, updated_at) => direction
     * @param int|null                       $pageSize null: the grid's default
     * @param GridBoardDto|null              $board    null: a table only
     * @param array<string, int|string|bool> $options  settings of the grid that win over the stored ones, as GridOptionCatalogInterface compiles them
     */
    public function __construct(
        public array $columns,
        public array $sort,
        public ?int $pageSize,
        public ?GridBoardDto $board = null,
        public array $options = [],
    ) {
    }

    /**
     * @param array<string, mixed> $definition as compiled by GridViewCompiler
     */
    public static function fromCompiled(array $definition): self
    {
        $columns = [];
        foreach (\is_array($definition['columns'] ?? null) ? $definition['columns'] : [] as $column) {
            if (!\is_array($column) || !\is_string($column['key'] ?? null)) {
                continue;
            }
            /** @var array<string, mixed> $options compiled: a map */
            $options = \is_array($column['options'] ?? null) ? $column['options'] : [];
            $columns[] = new GridColumnDto(
                $column['key'],
                \is_string($column['field'] ?? null) ? $column['field'] : null,
                \is_string($column['template'] ?? null) ? $column['template'] : null,
                \is_array($column['sources'] ?? null) ? array_values(array_filter($column['sources'], is_string(...))) : [],
                \is_string($column['label'] ?? null) ? $column['label'] : null,
                \is_string($column['renderer'] ?? null) ? $column['renderer'] : null,
                $options,
                true === ($column['hidden'] ?? false),
                false !== ($column['sortable'] ?? true),
                false !== ($column['filter'] ?? true),
                \is_int($column['priority'] ?? null) ? $column['priority'] : null,
            );
        }
        $sort = [];
        foreach (\is_array($definition['sort'] ?? null) ? $definition['sort'] : [] as $key => $direction) {
            if (\is_string($key) && \in_array($direction, ['asc', 'desc'], true)) {
                $sort[$key] = $direction;
            }
        }

        $options = [];
        foreach (\is_array($definition['options'] ?? null) ? $definition['options'] : [] as $name => $value) {
            if (\is_string($name) && (\is_int($value) || \is_string($value) || \is_bool($value))) {
                $options[$name] = $value;
            }
        }

        return new self($columns, $sort, \is_int($definition['pageSize'] ?? null) ? $definition['pageSize'] : null, GridBoardDto::fromCompiled($definition['board'] ?? null), $options);
    }

    public function column(string $key): ?GridColumnDto
    {
        foreach ($this->columns as $column) {
            if ($column->key === $key) {
                return $column;
            }
        }

        return null;
    }
}
