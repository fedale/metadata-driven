<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\View;

use App\Module\Metadata\Application\Translation\DefinedTexts;
use App\Module\Metadata\Contract\Dto\GridBoardDto;
use App\Module\Metadata\Contract\Dto\GridViewDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Contract\GridOptionCatalogInterface;
use App\Module\Metadata\Contract\GridRendererCatalogInterface;
use App\Module\Metadata\Domain\Model\MachineName;
use App\Shared\Message\Message;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Turns the YAML definition of a grid view into its compiled form, checked against the
 * object: every column names a readable field, or is a virtual column built from some.
 *
 *     columns:                                   # in order
 *       - username                               # a field: its label, filter and sort
 *       - { field: email, label: E-mail }
 *       - { field: bio, renderer: truncate, options: { length: 60 } }
 *       - { field: active, hidden: true }        # off until the user turns it on
 *       - tags                                   # a many-to-many or file field: never sortable
 *       - { name: fullname, label: Full name, template: '{firstname} {lastname}' }
 *     sort: { lastname: asc }                    # optional: the initial order
 *     page_size: 50                              # optional
 *     board:                                     # optional: the records in lanes too
 *       group_by: stage                          # a select or status field: a lane per value
 *       title: lastname                          # optional: the column heading a card
 *       total: { field: amount, by: currency }   # optional: a total per lane (and currency)
 *       default: true                            # optional: opens as a board (false: as a table)
 *     options: { show_export: false }            # optional: the settings of this grid alone
 *
 * Every error is collected and reported at once under the "source" input, as a Message to show
 * in the user's language.
 */
final class GridViewCompiler
{
    public const string INPUT = 'source';
    private const array ROOT_KEYS = ['columns', 'sort', 'page_size', 'board', 'options'];
    private const array BOARD_KEYS = ['group_by', 'title', 'total', 'default'];
    /** The path that prefixes the errors of the board. */
    private const string BOARD = '"board"';
    private const array COLUMN_KEYS = ['field', 'name', 'template', 'label', 'renderer', 'options', 'hidden', 'sortable', 'filter', 'priority'];

    /** @var list<string|Message> */
    private array $errors = [];

    public function __construct(
        private readonly FieldTypeCatalogInterface $fieldTypes,
        private readonly GridRendererCatalogInterface $renderers,
        private readonly GridOptionCatalogInterface $options,
        private readonly DefinedTexts $texts,
    ) {
    }

    /**
     * @return array{columns: list<array<string, mixed>>, sort: array<string, string>, pageSize: int|null, board?: array{groupBy: string, title: string|null, totalField: string|null, totalBy: string|null, opensAs: 'board'|'table'|null}, options?: array<string, int|string|bool>}
     *
     * @throws MetadataInputInvalid
     */
    public function compile(ObjectDefinitionDto $object, string $source): array
    {
        $this->errors = [];
        try {
            $definition = Yaml::parse($source);
        } catch (ParseException $e) {
            throw new MetadataInputInvalid([self::INPUT => [new Message('metadata.grid_view.invalid_yaml', 'Invalid YAML: %error%', ['error' => $e->getMessage()])]]);
        }
        if (!\is_array($definition) || array_is_list($definition)) {
            throw new MetadataInputInvalid([self::INPUT => [new Message('metadata.grid_view.not_a_map', 'The definition must be a map with at least "columns".')]]);
        }
        $this->unknownKeys('(grid)', $definition, self::ROOT_KEYS);

        $columns = [];
        $list = $definition['columns'] ?? null;
        if (!\is_array($list) || !array_is_list($list) || [] === $list) {
            $this->errors[] = new Message('metadata.grid_view.columns_invalid', '"columns" must be a non-empty list.');
            $list = [];
        }
        foreach ($list as $index => $column) {
            $compiled = $this->column($object, $index + 1, \is_string($column) ? ['field' => $column] : $column);
            if (null === $compiled) {
                continue;
            }
            $key = $compiled['key'];
            if (isset($columns[$key])) {
                $this->errors[] = new Message('metadata.grid_view.column_twice', 'Column "%column%" is listed twice.', ['column' => $key]);
                continue;
            }
            $columns[$key] = $compiled;
        }

        $compiled = [
            'columns' => array_values($columns),
            'sort' => $this->sort($definition['sort'] ?? [], $columns),
            'pageSize' => $this->pageSize($definition['page_size'] ?? null),
        ];
        // Only when there is one: the other views compile as they always did.
        $board = isset($definition['board']) ? $this->board($object, $definition['board'], $columns) : null;
        if (null !== $board) {
            $compiled['board'] = $board;
        }
        $options = isset($definition['options']) ? $this->options($definition['options'], $definition['board'] ?? null) : [];
        if ([] !== $options) {
            $compiled['options'] = $options;
        }
        if ([] !== $this->errors) {
            throw new MetadataInputInvalid([self::INPUT => $this->errors]);
        }

        return $compiled;
    }

    /**
     * @return array{key: string, field: string|null, template: string|null, sources: list<string>, label: string|null, renderer: string|null, options: array<string, mixed>, hidden: bool, sortable: bool, filter: bool, priority?: int}|null null when invalid
     */
    private function column(ObjectDefinitionDto $object, int $position, mixed $column): ?array
    {
        if (!\is_array($column) || array_is_list($column)) {
            $this->errors[] = new Message('metadata.grid_view.column_invalid', 'Column #%position% must be a field name or a map.', ['position' => $position]);

            return null;
        }
        // The path that prefixes the errors of the column: a Message, to name it in the user's language.
        $path = new Message('metadata.grid_view.column_at', 'Column #%position%', ['position' => $position]);
        $this->unknownKeys($path, $column, self::COLUMN_KEYS);

        $field = $column['field'] ?? null;
        $name = $column['name'] ?? null;
        $template = $column['template'] ?? null;
        $sources = [];
        if (null !== $field) {
            if (null !== $name || null !== $template) {
                $this->errors[] = new Message('metadata.grid_view.field_and_virtual', '%path%: a field column takes "field"; a virtual column takes "name" and "template", not both.', ['path' => $path]);

                return null;
            }
            if (!\is_string($field) || !$this->readable($object, $field, $path)) {
                return null;
            }
            $key = $field;
        } else {
            if (!\is_string($name) || 1 !== preg_match(MachineName::PATTERN, $name) || \strlen($name) > MachineName::MAX_LENGTH) {
                $this->errors[] = new Message('metadata.grid_view.column_unnamed', '%path%: give it a "field", or a "name" (lowercase letters, digits and single underscores) and a "template".', ['path' => $path]);

                return null;
            }
            $path = new Message('metadata.grid_view.column_named', 'Column "%column%"', ['column' => $name]);
            if ($object->hasField($name)) {
                $this->errors[] = new Message('metadata.grid_view.virtual_name_taken', '%path%: "%name%" is a field of "%object%": a virtual column needs a name of its own.', ['path' => $path, 'name' => $name, 'object' => $object->name]);

                return null;
            }
            if (!\is_string($template) || '' === trim($template) || mb_strlen($template) > GridViewDto::MAX_TEMPLATE_LENGTH) {
                $this->errors[] = new Message('metadata.grid_view.template_invalid', '%path%: "template" must be a text with {field} tokens, at most %max% characters.', ['path' => $path, 'max' => GridViewDto::MAX_TEMPLATE_LENGTH]);

                return null;
            }
            $sources = array_values(array_unique(ViewDefinitionDto::tokens($template)));
            if ([] === $sources) {
                $this->errors[] = new Message('metadata.grid_view.template_without_field', '%path%: the template places no {field}.', ['path' => $path]);

                return null;
            }
            foreach ($sources as $source) {
                if (!$this->readable($object, $source, $path)) {
                    return null;
                }
                if (null !== $object->field($source)->relation()) {
                    $this->errors[] = new Message('metadata.grid_view.template_relation', '%path%: {%field%} is a relation: show it in a column of its own.', ['path' => $path, 'field' => $source]);

                    return null;
                }
                // A many-to-many field (a set of records) or a file (an id) has no text to join.
                if (!$this->fieldTypes->isSortable($object->field($source)->type)) {
                    $this->errors[] = new Message('metadata.grid_view.template_not_joinable', '%path%: {%field%} is a %type% field: show it in a column of its own.', ['path' => $path, 'field' => $source, 'type' => str_replace('_', '-', $object->field($source)->type)]);

                    return null;
                }
            }
            $key = $name;
        }
        // The records a many-to-many field links to, and a file, have no order of their own.
        $sortable = $this->flag($path, $column, 'sortable', true);
        if (\is_string($field) && !$this->fieldTypes->isSortable($object->field($field)->type)) {
            if (true === ($column['sortable'] ?? false)) {
                $this->errors[] = new Message('metadata.grid_view.not_sortable', '%path%: "%field%" is a %type% field: it cannot be sorted.', ['path' => $path, 'field' => $field, 'type' => str_replace('_', '-', $object->field($field)->type)]);
            }
            $sortable = false;
        }

        return [
            'key' => $key,
            'field' => \is_string($field) ? $field : null,
            'template' => \is_string($template) ? $template : null,
            'sources' => $sources,
            'label' => $this->label($path, $column['label'] ?? null),
            ...$this->renderer($path, $column['renderer'] ?? null, $column['options'] ?? null),
            'hidden' => $this->flag($path, $column, 'hidden', false),
            'sortable' => $sortable,
            'filter' => $this->flag($path, $column, 'filter', true),
            // Only when there is one: the other columns compile as they always did.
            ...$this->priority($path, $column['priority'] ?? null),
        ];
    }

    /**
     * A field the grid may show: a write-only one (a password) never leaves the server.
     */
    private function readable(ObjectDefinitionDto $object, string $field, string|Message $path): bool
    {
        if (!$object->hasField($field)) {
            $this->errors[] = new Message('metadata.grid_view.field_unknown', '%path%: object "%object%" has no field "%field%".', ['path' => $path, 'object' => $object->name, 'field' => $field]);

            return false;
        }
        if ($this->fieldTypes->isWriteOnly($object->field($field)->type)) {
            $this->errors[] = new Message('metadata.grid_view.field_write_only', '%path%: "%field%" is write-only: it cannot be shown.', ['path' => $path, 'field' => $field]);

            return false;
        }

        return true;
    }

    /**
     * @return array{renderer: string|null, options: array<string, mixed>}
     */
    private function renderer(string|Message $path, mixed $renderer, mixed $options): array
    {
        if (null === $renderer) {
            if (null !== $options) {
                $this->errors[] = new Message('metadata.grid_view.options_without_renderer', '%path%: "options" go with a "renderer".', ['path' => $path]);
            }

            return ['renderer' => null, 'options' => []];
        }
        if (!\is_string($renderer) || !\in_array($renderer, $this->renderers->names(), true)) {
            $this->errors[] = new Message('metadata.grid_view.renderer_invalid', '%path%: "renderer" must be one of %renderers%.', ['path' => $path, 'renderers' => implode(', ', $this->renderers->names())]);

            return ['renderer' => null, 'options' => []];
        }
        $options ??= [];
        if (!\is_array($options) || ([] !== $options && array_is_list($options))) {
            $this->errors[] = new Message('metadata.grid_view.options_invalid', '%path%: "options" must be a map.', ['path' => $path]);

            return ['renderer' => $renderer, 'options' => []];
        }
        /** @var array<string, mixed> $map a map: its keys are strings */
        $map = $options;
        foreach ($this->renderers->optionErrors($renderer, $map) as $error) {
            $this->errors[] = new Message('metadata.grid_view.option_invalid', '%path%: %error%', ['path' => $path, 'error' => $error]);
        }

        return ['renderer' => $renderer, 'options' => $map];
    }

    /**
     * @param array<string, array<string, mixed>> $columns
     *
     * @return array<string, string>
     */
    private function sort(mixed $sort, array $columns): array
    {
        if (!\is_array($sort) || ([] !== $sort && array_is_list($sort))) {
            $this->errors[] = new Message('metadata.grid_view.sort_invalid', '"sort" must be a map of column => asc or desc.');

            return [];
        }
        $compiled = [];
        foreach ($sort as $key => $direction) {
            $sortable = \in_array($key, GridViewDto::SYSTEM_SORT_COLUMNS, true) || true === ($columns[$key]['sortable'] ?? false);
            if (!$sortable) {
                $this->errors[] = new Message('metadata.grid_view.sort_column_invalid', '"sort": "%column%" is no sortable column of the grid (nor created_at, updated_at).', ['column' => (string) $key]);
                continue;
            }
            if (!\in_array($direction, ['asc', 'desc'], true)) {
                $this->errors[] = new Message('metadata.grid_view.sort_direction_invalid', '"sort": the direction of "%column%" must be asc or desc.', ['column' => (string) $key]);
                continue;
            }
            $compiled[(string) $key] = $direction;
        }

        return $compiled;
    }

    /**
     * @return array{priority?: int}
     */
    private function priority(string|Message $path, mixed $priority): array
    {
        if (null !== $priority && (!\is_int($priority) || $priority < 0 || $priority > GridViewDto::MAX_PRIORITY)) {
            $this->errors[] = new Message('metadata.grid_view.priority_invalid', '%path%: "priority" must be an integer from 0 to %max%.', ['path' => $path, 'max' => GridViewDto::MAX_PRIORITY]);

            return [];
        }

        return null === $priority ? [] : ['priority' => $priority];
    }

    private function pageSize(mixed $pageSize): ?int
    {
        if (null !== $pageSize && (!\is_int($pageSize) || $pageSize < 1 || $pageSize > GridViewDto::MAX_PAGE_SIZE)) {
            $this->errors[] = new Message('metadata.grid_view.page_size_invalid', '"page_size" must be an integer from 1 to %max%.', ['max' => GridViewDto::MAX_PAGE_SIZE]);

            return null;
        }

        return $pageSize;
    }

    /**
     * The settings of the grid the view decides itself, named and checked as they are.
     *
     * @param mixed $board as written: it has a say in how the grid opens
     *
     * @return array<string, int|string|bool>
     */
    private function options(mixed $options, mixed $board): array
    {
        $path = '"options"';
        if (!\is_array($options) || ([] !== $options && array_is_list($options))) {
            $this->errors[] = new Message('metadata.grid_view.grid_options_invalid', '"options" must be a map of settings of the grid.');

            return [];
        }
        if (\array_key_exists('page_size', $options)) {
            $this->errors[] = new Message('metadata.grid_view.grid_option_page_size', '"options": "page_size" is a key of the view: write it next to "columns".');
            unset($options['page_size']);
        }
        $names = $this->options->names();
        $this->unknownKeys($path, $options, $names);

        $compiled = [];
        foreach (array_intersect_key($options, array_flip($names)) as $name => $value) {
            $name = (string) $name;
            $errors = $this->options->errors($name, $value);
            foreach ($errors as $error) {
                $this->errors[] = new Message('metadata.grid_view.grid_option_invalid', '"options": "%option%": %error%', ['option' => $name, 'error' => $error]);
            }
            if ([] === $errors) {
                $compiled[$name] = $this->options->compile($name, $value);
            }
        }
        $opens = $compiled[GridOptionCatalogInterface::RENDERER] ?? null;
        if (null !== $opens && \is_array($board) && isset($board['default'])) {
            $this->errors[] = new Message('metadata.grid_view.grid_option_renderer_twice', '"options": "renderer" and the "default" of "board" both say how the grid opens: keep one.');
        } elseif ('board' === $opens && null === $board) {
            $this->errors[] = new Message('metadata.grid_view.grid_option_renderer_board', '"options": "renderer" is a board, and the view has none.');
        }

        return $compiled;
    }

    /**
     * @param array<string, array<string, mixed>> $columns
     *
     * @return array{groupBy: string, title: string|null, totalField: string|null, totalBy: string|null, opensAs: 'board'|'table'|null}|null null when invalid
     */
    private function board(ObjectDefinitionDto $object, mixed $board, array $columns): ?array
    {
        if (!\is_array($board) || array_is_list($board)) {
            $this->errors[] = new Message('metadata.grid_view.board_invalid', '"board" must be a map with at least "group_by".');

            return null;
        }
        $this->unknownKeys(self::BOARD, $board, self::BOARD_KEYS);

        $groupBy = $this->fieldOf($object, $board['group_by'] ?? null, GridBoardDto::GROUP_TYPES);
        if (null === $groupBy) {
            $this->errors[] = new Message('metadata.grid_view.board_group_by_invalid', '"board": "group_by" must be a select or status field of "%object%".', ['object' => $object->name]);
        } else {
            $lanes = \count($this->fieldTypes->conditionValues($object->field($groupBy)->type, $object->field($groupBy)->settings) ?? []);
            if ($lanes > GridBoardDto::MAX_LANES) {
                $this->errors[] = new Message('metadata.grid_view.board_too_many_lanes', '"board": "%field%" has %count% values, and a board at most %max% lanes.', ['field' => $groupBy, 'count' => $lanes, 'max' => GridBoardDto::MAX_LANES]);
            }
        }

        $title = $board['title'] ?? null;
        if (null !== $title && (!\is_string($title) || !isset($columns[$title]))) {
            $this->errors[] = new Message('metadata.grid_view.board_title_invalid', '"board": "title" must be a column of the grid.');
            $title = null;
        }
        [$totalField, $totalBy] = isset($board['total']) ? $this->boardTotal($object, $board['total']) : [null, null];
        // Not said is not "no": the settings of the object's grids decide then.
        $opensAs = isset($board['default']) ? ($this->flag(self::BOARD, $board, 'default', false) ? 'board' : 'table') : null;

        return null === $groupBy ? null : ['groupBy' => $groupBy, 'title' => $title, 'totalField' => $totalField, 'totalBy' => $totalBy, 'opensAs' => $opensAs];
    }

    /**
     * @return array{string|null, string|null} the number to add up, and what tells its amounts apart
     */
    private function boardTotal(ObjectDefinitionDto $object, mixed $total): array
    {
        $field = \is_array($total) ? $this->fieldOf($object, $total['field'] ?? null) : null;
        if (!\is_array($total) || null === $field || !$this->fieldTypes->isNumeric($object->field($field)->type, $object->field($field)->settings)) {
            $this->errors[] = new Message('metadata.grid_view.board_total_invalid', '"board": "total" must be a map whose "field" is a number of "%object%".', ['object' => $object->name]);

            return [null, null];
        }
        $this->unknownKeys('"board.total"', $total, ['field', 'by']);
        if (!isset($total['by'])) {
            return [$field, null];
        }
        $by = $this->fieldOf($object, $total['by'], GridBoardDto::TOTAL_BY_TYPES);
        if (null === $by) {
            $this->errors[] = new Message('metadata.grid_view.board_total_by_invalid', '"board": the "by" of "total" must be a currency or select field of "%object%".', ['object' => $object->name]);
        }

        return [$field, $by];
    }

    /**
     * @param list<string>|null $types null for any
     */
    private function fieldOf(ObjectDefinitionDto $object, mixed $name, ?array $types = null): ?string
    {
        return \is_string($name) && $object->hasField($name) && (null === $types || \in_array($object->field($name)->type, $types, true)) ? $name : null;
    }

    private function label(string|Message $path, mixed $label): ?string
    {
        if (null === $label) {
            return null;
        }
        if (!\is_string($label) || '' === trim($label) || mb_strlen($label) > GridViewDto::MAX_LABEL_LENGTH) {
            $this->errors[] = new Message('metadata.grid_view.label_invalid', '%path%: "label" must be a text of 1 to %max% characters.', ['path' => $path, 'max' => GridViewDto::MAX_LABEL_LENGTH]);

            return null;
        }
        if (null !== $error = $this->texts->errorFor($path, $label)) {
            $this->errors[] = $error;
        }

        return trim($label);
    }

    /**
     * @param array<mixed> $column
     */
    private function flag(string|Message $path, array $column, string $key, bool $default): bool
    {
        $value = $column[$key] ?? $default;
        if (!\is_bool($value)) {
            $this->errors[] = new Message('metadata.grid_view.flag_invalid', '%path%: "%key%" must be true or false.', ['path' => $path, 'key' => $key]);

            return $default;
        }

        return $value;
    }

    /**
     * @param array<mixed> $map
     * @param list<string> $allowed
     */
    private function unknownKeys(string|Message $path, array $map, array $allowed): void
    {
        foreach (array_diff(array_keys($map), $allowed) as $key) {
            $this->errors[] = new Message('metadata.grid_view.unknown_key', '%path%: unknown key "%key%" (allowed: %allowed%).', ['path' => $path, 'key' => (string) $key, 'allowed' => implode(', ', $allowed)]);
        }
    }
}
