<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use App\Module\FieldType\Contract\Dto\Widget;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\GridColumnDto;
use App\Module\Metadata\Contract\Dto\GridViewDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Preference\Contract\Dto\Formats;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Application\Grid\RecordGridSourceInterface;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Contract\Dto\RecordActionLink;
use App\Module\Record\Contract\RecordColumnsInterface;
use App\Module\Search\Contract\SearchConfigurationInterface;
use Fedale\GridviewBundle\Column\ActionButton;
use Fedale\GridviewBundle\Column\Config\AbstractColumnConfig;
use Fedale\GridviewBundle\Column\Config\ActionColumn;
use Fedale\GridviewBundle\Column\Config\BooleanColumn;
use Fedale\GridviewBundle\Column\Config\CheckboxColumn;
use Fedale\GridviewBundle\Column\Config\ColorColumn;
use Fedale\GridviewBundle\Column\Config\CountryColumn;
use Fedale\GridviewBundle\Column\Config\CurrencyColumn;
use Fedale\GridviewBundle\Column\Config\DateColumn;
use Fedale\GridviewBundle\Column\Config\DatetimeColumn;
use Fedale\GridviewBundle\Column\Config\EmailColumn;
use Fedale\GridviewBundle\Column\Config\LanguageColumn;
use Fedale\GridviewBundle\Column\Config\NumberColumn;
use Fedale\GridviewBundle\Column\Config\SelectColumn;
use Fedale\GridviewBundle\Column\Config\TelColumn;
use Fedale\GridviewBundle\Column\Config\TextColumn;
use Fedale\GridviewBundle\Column\Config\TimeColumn;
use Fedale\GridviewBundle\Column\Config\UrlColumn;
use Fedale\GridviewBundle\Contract\SearchModelInterface;
use Fedale\GridviewBundle\Export\ExporterInterface;
use Fedale\GridviewBundle\Export\GridExporterRegistry;
use Fedale\GridviewBundle\Filter\FilterType;
use Fedale\GridviewBundle\Grid\Gridview;
use Fedale\GridviewBundle\Grid\GridviewBuilderFactory;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Intl\Languages;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Markup;

/**
 * Builds the grid of an object at runtime, fed by the record grid source: one column per field
 * (write-only ones, such as passwords, left out), with the filter and the rendering of its
 * field type; or the columns of a grid view, with their labels, cell renderers, virtual
 * columns, initial sort and page size.
 */
final class RecordGridFactory
{
    public const int DEFAULT_PAGE_SIZE = 25;
    /** The most labels in use the filter of a tags field lists; past them it takes a text. */
    public const int MAX_FILTER_LABELS = 200;

    public function __construct(
        private readonly GridviewBuilderFactory $builders,
        private readonly SearchModelInterface $searchModel,
        private readonly RecordGridSourceInterface $source,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly SearchConfigurationInterface $search,
        private readonly GridExporterRegistry $exporters,
        private readonly UrlGeneratorInterface $urls,
        private readonly GridRenderers $renderers,
        private readonly FileCell $fileCell,
        private readonly FormatsInterface $formats,
        private readonly FieldAccess $fieldAccess,
        /** @var iterable<RecordColumnsInterface> */
        #[AutowireIterator('app.record_columns')]
        private readonly iterable $extraColumns = [],
    ) {
    }

    /**
     * The grid of a view other than the default one has an id of its own: its saved searches
     * and column preferences name columns the other grids may not have.
     */
    public static function gridId(ObjectDefinitionDto $object, ?ViewDefinitionDto $view = null): string
    {
        return 'record_'.$object->name.(null === $view || $view->isDefault ? '' : '__'.$view->name);
    }

    /**
     * @param ViewDefinitionDto|null $view             a grid view; null for one column per field
     * @param list<RecordActionLink> $selectionActions what the user may do on a selection (other
     *                                                 modules' actions): the selection column and
     *                                                 the bulk bar, a button each
     */
    public function create(ObjectDefinitionDto $object, ?ViewDefinitionDto $view = null, array $selectionActions = []): Gridview
    {
        $hidden = $this->fieldAccess->unreadable($object);
        $grid = null === $view?->grid ? null : self::readable($view->grid, $hidden);
        $dataProvider = [
            'dataSource' => $this->source,
            'model' => ['object' => $object->name],
            'identifier' => 'id',
            'pagination' => ['defaultPageSize' => $grid->pageSize ?? self::DEFAULT_PAGE_SIZE],
        ];
        if (null === $grid) {
            $columns = [];
            // Every field, the system ones last: those start hidden, the "Columns" menu turns
            // them on.
            foreach ($object->fields as $field) {
                $type = $this->fieldTypes->get($field->type);
                if ($type->isWriteOnly() || isset($hidden[$field->name])) {
                    continue;
                }
                $column = $this->column($object, $field, $type->widget($field->settings))->label($field->label);
                if ($field->isSystem) {
                    $column->visible(false);
                }
                // A file column holds an id, a many-to-many one a set of records: there is no
                // order to sort them by (the bundle's columns are sortable unless told otherwise).
                $columns[] = $column->sortable($type->isSortable());
            }
        } else {
            $columns = array_map(fn (GridColumnDto $column): AbstractColumnConfig => $this->viewColumn($object, $column), $grid->columns);
            // The source filters a virtual column on its fields; the sort map orders by them.
            $dataProvider['model']['virtual'] = array_column(array_map(
                static fn (GridColumnDto $column): array => [$column->key, $column->sources],
                array_filter($grid->columns, static fn (GridColumnDto $column): bool => $column->isVirtual()),
            ), 1, 0);
            $dataProvider['sort'] = ['map' => $this->sortMap($grid), 'default' => $grid->sort];
            // The system fields the view does not list come after its columns, hidden: the
            // "Columns" menu turns them on.
            $listed = [];
            foreach ($grid->columns as $column) {
                $listed[$column->key] = true;
                if (null !== $column->field) {
                    $listed[$column->field] = true;
                }
            }
            foreach ($object->fields as $field) {
                if (!$field->isSystem || isset($listed[$field->name]) || isset($hidden[$field->name])) {
                    continue;
                }
                $columns[] = $this->column($object, $field, $this->fieldTypes->get($field->type)->widget($field->settings))->label($field->label)->visible(false);
                $dataProvider['sort']['map'][$field->name] = $field->name;
            }
        }
        // Other modules' columns (RecordColumnsInterface), after the fields: shown on the grid of
        // every field, hidden on a view's (its columns are its author's choice; the "Columns"
        // menu turns them on). The source fills them, a page at a time.
        foreach ($this->extraColumns as $provider) {
            foreach ($provider->columnsFor($object->name) as $extra) {
                $columns[] = TextColumn::new($extra->key())->label($extra->label)->sortable(false)->visible(null === $grid);
            }
        }
        $columns[] = $this->actions($object);
        if ([] !== $selectionActions) {
            array_unshift($columns, CheckboxColumn::new());
        }

        return $this->builders->createGridviewBuilder()
            ->setId(self::gridId($object, $view))
            // Must precede setColumns(): column filters are registered on the search model.
            ->setSearchModel($this->searchModel)
            ->setDataProvider($dataProvider)
            ->setColumns($columns)
            ->setOptions($this->options($object, $view, $selectionActions))
            ->renderGridview();
    }

    /**
     * The grid options of an object. Also handed to the UI settings modal by
     * RecordGridDescriptors: one source, so its copy cannot drift from the real grid.
     *
     * @param list<RecordActionLink> $selectionActions see create()
     *
     * @return array<string, mixed>
     */
    public function options(ObjectDefinitionDto $object, ?ViewDefinitionDto $view = null, array $selectionActions = []): array
    {
        // A view other than the default one has a page (and an export) of its own.
        $named = null !== $view && !$view->isDefault;
        $layout = ['toolbar' => '{globalSearch} {filterSubmit} {spacer} {savedSearch} {columnVisibility} {export}'];
        $crud = [];
        if ([] !== $selectionActions) {
            // The bulk bar shows once a row is selected; its buttons open the bundle's modal on
            // their url, the selection appended (gridview-selection#bulk).
            $layout['shell'] = '{restrictionNotice} {header} {bulkBar} {dataview} {footer}';
            $crud = ['crud' => ['bulkActions' => array_combine(
                array_map(static fn (int $i): string => 'action_'.$i, array_keys($selectionActions)),
                array_map(static fn (RecordActionLink $action): array => ['url' => $action->url, 'label' => $action->label, 'variant' => ''], $selectionActions),
            )]];
        }

        return [
            'display' => [
                'title' => $object->labelPlural,
                'layout' => $layout,
            ],
            // The fields of the search box: configured in the metadata, or every text-like field.
            'behavior' => ['globalSearch' => $this->search->fieldsFor($object)],
            'integration' => [
                'routeName' => $named ? 'record_grid' : 'record_index',
                'export' => [
                    'url' => $named
                        ? $this->urls->generate('record_grid_export', ['object' => $object->name, 'grid' => $view->name])
                        : $this->urls->generate('record_export', ['object' => $object->name]),
                    'formats' => array_map(
                        static fn (ExporterInterface $exporter): array => ['key' => $exporter->getKey(), 'label' => $exporter->getLabel()],
                        array_values($this->exporters->all()),
                    ),
                    'followsUi' => true,
                ],
                ...$crud,
            ],
        ];
    }

    /**
     * A column of a grid view: a field, with its type's column unless a renderer draws the
     * cells, or a virtual column joining its fields through the template.
     */
    private function viewColumn(ObjectDefinitionDto $object, GridColumnDto $column): AbstractColumnConfig
    {
        if (null === $column->field) {
            $fields = [];
            foreach ($column->sources as $source) {
                $field = $object->field($source);
                $fields[$source] = [$field, $this->fieldTypes->get($field->type)->widget($field->settings)];
            }
            $formats = $this->formats->current();
            $text = static function (array $row) use ($column, $fields, $formats): string {
                return trim((string) preg_replace_callback(
                    ViewDefinitionDto::TOKEN_PATTERN,
                    static fn (array $token): string => isset($fields[$token[1]]) ? self::text($fields[$token[1]][0], $fields[$token[1]][1], $row, $formats) : '',
                    (string) $column->template,
                ));
            };
            $config = TextColumn::new($column->key)->label($column->label ?? $column->key);
            if ($column->filter) {
                $config->filterText();
            }
        } else {
            $field = $object->field($column->field);
            $widget = $this->fieldTypes->get($field->type)->widget($field->settings);
            $formats = $this->formats->current();
            $text = static fn (array $row): string => self::text($field, $widget, $row, $formats);
            $config = $this->column($object, $field, $widget)->label($column->label ?? $field->label);
            if (!$column->filter) {
                $config->filter(false);
            }
        }
        $config->sortable($column->sortable);
        if ($column->hidden) {
            $config->visible(false);
        }

        if (null !== $column->renderer) {
            $renderer = $this->renderers->get($column->renderer);
            $key = $column->field;
            $config->value(static fn (array $row): Markup => new Markup($renderer->render(null === $key ? null : ($row[$key] ?? null), $text($row), $column->options), 'UTF-8'));
        } elseif (null === $column->field) {
            $config->value($text);
        }

        return $config;
    }

    /**
     * A grid view as the user may see it: the columns of a field they may not read left out,
     * and the virtual columns joining one, with their initial sort; the source refuses to sort,
     * filter or join a field the user may not read (FieldAccess), which would fail the grid.
     *
     * @param array<string, true> $hidden the fields the user may not read
     */
    private static function readable(GridViewDto $grid, array $hidden): GridViewDto
    {
        if ([] === $hidden) {
            return $grid;
        }
        $columns = array_values(array_filter($grid->columns, static fn (GridColumnDto $column): bool => null === $column->field
            ? [] === array_intersect_key(array_flip($column->sources), $hidden)
            : !isset($hidden[$column->field])));
        $removed = array_diff(array_map(static fn (GridColumnDto $column): string => $column->key, $grid->columns), array_map(static fn (GridColumnDto $column): string => $column->key, $columns));
        $sort = array_diff_key($grid->sort, $hidden, array_flip($removed));

        return new GridViewDto($columns, $sort, $grid->pageSize);
    }

    /**
     * The sort map of a grid view: a field sorts on itself, a virtual column on its fields; a
     * system column of the initial sort on itself.
     *
     * @return array<string, string|array{asc: list<string>, desc: list<string>}>
     */
    private function sortMap(GridViewDto $grid): array
    {
        $map = [];
        foreach ($grid->columns as $column) {
            if ($column->sortable) {
                $map[$column->key] = $column->isVirtual() ? ['asc' => $column->sources, 'desc' => $column->sources] : $column->key;
            }
        }
        foreach (array_keys($grid->sort) as $key) {
            $map[$key] ??= $key;
        }

        return $map;
    }

    /**
     * A value as the grid shows it: the label of a choice or of a related record.
     *
     * @param array<mixed> $row
     */
    private static function text(FieldDefinitionDto $field, Widget $widget, array $row, Formats $formats): string
    {
        $value = $row[$field->name] ?? null;

        return match (true) {
            WidgetKind::Relation === $widget->kind && $widget->isMultiple(), WidgetKind::Media === $widget->kind => self::linkedLabels($field->name, $row),
            null === $value => '',
            WidgetKind::Relation === $widget->kind => \is_string($label = $row[$field->name.RecordGridSourceInterface::LABEL_SUFFIX] ?? null) ? $label : (\is_string($value) ? RecordLabels::fallback($value) : ''),
            WidgetKind::Choice === $widget->kind && \is_scalar($value) => $widget->choices()[(string) $value] ?? (string) $value,
            WidgetKind::Tags === $widget->kind => self::tags($value),
            \is_string($value) && \in_array($widget->kind, [WidgetKind::Country, WidgetKind::Language, WidgetKind::Currency], true) => self::codeName($widget->kind, $value),
            \is_bool($value) => $value ? '✓' : '✗',
            \in_array($widget->kind, [WidgetKind::Date, WidgetKind::DateTime, WidgetKind::Time], true) => self::when($widget, $value, $formats),
            \in_array($widget->kind, [WidgetKind::Integer, WidgetKind::Number], true) && is_numeric($value) => $formats->number($value, self::decimals($widget)),
            \is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * A date, a time or a date and time, in the user's formats: a moment (a date and time) in
     * their time zone, a day or a time of day as it is. A value that is no date is written as it
     * is.
     */
    private static function when(Widget $widget, mixed $value, Formats $formats): string
    {
        if (null === $value || '' === $value) {
            return '';
        }
        if (!$value instanceof \DateTimeInterface) {
            try {
                $value = new \DateTimeImmutable(\is_scalar($value) ? (string) $value : '');
            } catch (\Exception) {
                return \is_scalar($value) ? (string) $value : '';
            }
        }

        return match ($widget->kind) {
            WidgetKind::DateTime => $formats->dateTime($value),
            WidgetKind::Time => $formats->time($value, true === ($widget->options['seconds'] ?? false)),
            default => $formats->date($value),
        };
    }

    /** The decimals a number field shows: its scale (2 by default), none for an integer. */
    private static function decimals(Widget $widget): int
    {
        return WidgetKind::Integer === $widget->kind ? 0 : (\is_int($widget->options['scale'] ?? null) ? $widget->options['scale'] : 2);
    }

    /**
     * The labels of the records a many-to-many field links to, or the names of the files a file
     * field holds, joined by the source.
     *
     * @param array<mixed> $row
     */
    private static function linkedLabels(string $name, array $row): string
    {
        $labels = $row[$name.RecordGridSourceInterface::LABEL_SUFFIX] ?? null;

        return \is_string($labels) ? $labels : '';
    }

    /**
     * The name of a code in the user's language; the code itself when the list lacks it.
     */
    private static function codeName(WidgetKind $kind, string $code): string
    {
        try {
            return match ($kind) {
                WidgetKind::Country => Countries::getName($code),
                WidgetKind::Language => Languages::getName($code),
                default => Currencies::getName($code),
            };
        } catch (MissingResourceException) {
            return $code;
        }
    }

    /**
     * The labels of a tags field, joined as the export writes them.
     */
    private static function tags(mixed $value): string
    {
        return \is_array($value) ? implode(', ', array_filter($value, \is_string(...))) : '';
    }

    /**
     * The labels of a tags field as badges. Between them a text separator, hidden on screen: a
     * screen reader and the export read "Urgent, client x".
     */
    private static function tagBadges(mixed $value): Markup
    {
        $badges = array_map(
            static fn (string $label): string => '<span class="gv-badge">'.htmlspecialchars($label, \ENT_QUOTES).'</span>',
            \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [],
        );

        return new Markup([] === $badges ? '' : '<span class="md-tags-cell">'.implode('<span class="md-tags-cell__separator">, </span>', $badges).'</span>', 'UTF-8');
    }

    /**
     * The filter of a tags field: its labels to pick, any of them. They are the suggestions of
     * the field, or else the labels its records hold; past MAX_FILTER_LABELS of those, a text
     * the labels are matched against.
     */
    private function tagsFilter(ObjectDefinitionDto $object, FieldDefinitionDto $field, Widget $widget, AbstractColumnConfig $column): AbstractColumnConfig
    {
        $labels = \is_array($widget->options['suggestions'] ?? null) ? array_values(array_filter($widget->options['suggestions'], \is_string(...))) : [];
        if ([] === $labels) {
            $labels = $this->source->labelsInUse($object, $field->name, self::MAX_FILTER_LABELS + 1);
            if (\count($labels) > self::MAX_FILTER_LABELS) {
                return $column->filterText();
            }
        }

        return $column->filterRelation(choices: array_combine($labels, $labels), multiple: true, searchable: true);
    }

    private function column(ObjectDefinitionDto $object, FieldDefinitionDto $field, Widget $widget): AbstractColumnConfig
    {
        $name = $field->name;
        // Dates, times and numbers in the user's formats (docs/settings.md); the date filter's
        // calendar in their date format, starting on their first day of the week.
        $formats = $this->formats->current();
        $when = static fn (mixed $value): string => self::when($widget, $value, $formats);
        $number = static fn (mixed $value): string => is_numeric($value) ? $formats->number($value, self::decimals($widget)) : '';
        $dateFilter = ['type' => FilterType::Date->value, 'clientOptions' => ['altFormat' => $formats->pickerDateFormat(), 'firstDayOfWeek' => $formats->firstDayOfWeek()]];

        return match ($widget->kind) {
            WidgetKind::Text, WidgetKind::Textarea => TextColumn::new($name)->filterText(),
            WidgetKind::Email => EmailColumn::new($name)->filterText(),
            WidgetKind::Url => UrlColumn::new($name)->filterText(),
            WidgetKind::Tel => TelColumn::new($name)->filterText(),
            WidgetKind::Password => throw new \LogicException(\sprintf('Field "%s" is write-only: it has no grid column.', $name)),
            WidgetKind::Integer, WidgetKind::Number => NumberColumn::new($name)->decimals(self::decimals($widget))->formatter($number)->filterNumber(),
            WidgetKind::Boolean => BooleanColumn::new($name)->filterBoolean(),
            WidgetKind::Date => DateColumn::new($name)->formatter($when)->filter($dateFilter),
            WidgetKind::DateTime => DatetimeColumn::new($name)->formatter($when)->filter($dateFilter),
            WidgetKind::Time => TimeColumn::new($name)->formatter($when)->filterTime(),
            WidgetKind::Color => ColorColumn::new($name)->filterText(),
            // Named in the user's language (a country with its flag); filtered by picking
            // names, not by typing a code. Sorted on the code.
            WidgetKind::Country => CountryColumn::new($name)->filterRelation(choices: array_flip(Countries::getNames()), multiple: true, searchable: true),
            WidgetKind::Language => LanguageColumn::new($name)->filterRelation(choices: array_flip(Languages::getNames()), multiple: true, searchable: true),
            WidgetKind::Currency => CurrencyColumn::new($name)->filterRelation(choices: array_flip(Currencies::getNames()), multiple: true, searchable: true),
            // Shows the option label, filters and sorts on the stored value.
            WidgetKind::Choice => SelectColumn::new($name)->choices(array_flip($widget->choices())),
            // A many-to-many link shows the labels of the linked records and filters on their ids
            // (any of them), no sort.
            WidgetKind::Relation => $widget->isMultiple() ? $this->filterRecords(
                TextColumn::new($name)->value(static fn (array $row): string => self::linkedLabels($name, $row)),
                $widget,
            ) : $this->filterRecords(
                // One record: shows its label, filters on its id, sorts on its label.
                TextColumn::new($name)->value(static function (array $row) use ($name): string {
                    $label = $row[$name.RecordGridSourceInterface::LABEL_SUFFIX] ?? null;
                    $id = $row[$name] ?? null;

                    return \is_string($label) ? $label : (\is_string($id) ? RecordLabels::fallback($id) : '');
                }),
                $widget,
            ),
            // A link to each file, with a thumbnail for an image; filters on whether there is one.
            WidgetKind::Media => TextColumn::new($name)
                ->value(fn (array $row): Markup => new Markup($this->fileCell->render($name, $row), 'UTF-8'))
                ->filter(FilterType::Boolean),
            // A badge per label; filters on the labels held (any of those picked), no sort (a set).
            WidgetKind::Tags => $this->tagsFilter($object, $field, $widget, TextColumn::new($name)->value(static fn (array $row): Markup => self::tagBadges($row[$name] ?? null))),
        };
    }

    /**
     * The relation filter of a column pointing at the records of the widget's target, looked
     * up as the user types; several records at once.
     */
    private function filterRecords(AbstractColumnConfig $column, Widget $widget): AbstractColumnConfig
    {
        $target = $widget->options['target'] ?? '';

        return $column->filterRelation(
            ajaxUrl: $this->urls->generate('record_options', ['object' => \is_string($target) ? $target : '']),
            multiple: true,
            searchable: true,
            optionLabel: 'label',
            optionValue: 'id',
        );
    }

    private function actions(ObjectDefinitionDto $object): ActionColumn
    {
        $edit = new ActionButton(function (array $row) use ($object): string {
            $id = $row['id'] ?? null;
            if (!\is_string($id)) {
                return '';
            }
            $url = $this->urls->generate('record_edit', ['object' => $object->name, 'id' => $id]);

            return \sprintf('<a href="%s" data-turbo-frame="_top">Edit</a>', htmlspecialchars($url, \ENT_QUOTES));
        });

        return ActionColumn::new()->label(false)->layout('{edit}')->buttons(['edit' => $edit]);
    }
}
