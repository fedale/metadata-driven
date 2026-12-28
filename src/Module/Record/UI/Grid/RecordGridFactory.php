<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\Dto\Widget;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\GridBoardDto;
use App\Module\Metadata\Contract\Dto\GridColumnDto;
use App\Module\Metadata\Contract\Dto\GridViewDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Preference\Contract\Dto\Formats;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Application\FormPages;
use App\Module\Record\Application\Grid\RecordGridSourceInterface;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Application\RecordValueText;
use App\Module\Record\Contract\Dto\RecordActionLink;
use App\Module\Record\Contract\RecordColumnsInterface;
use App\Module\Record\UI\Controller\RecordMoveController;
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
use Symfony\Component\Intl\Languages;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Markup;

/**
 * Builds the grid of an object at runtime, fed by the record grid source: one column per field
 * (write-only ones, such as passwords, left out), with the filter and the rendering of its
 * field type; or the columns of a grid view, with their labels, cell renderers, virtual
 * columns, initial sort, page size and board.
 */
final class RecordGridFactory
{
    /** The most labels in use the filter of a tags field lists; past them it takes a text. */
    public const int MAX_FILTER_LABELS = 200;

    /** The toolbar of every record grid, before the settings take a part of it away. */
    public const string TOOLBAR = '{globalSearch} {filterSubmit} {spacer} {savedSearch} {columnVisibility} {export}';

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
        private readonly FormPages $formPages,
        private readonly TranslatorInterface $translator,
        private readonly AccessCheckerInterface $access,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly RecordGridRenderers $offered,
        private readonly GridOptions $gridOptions,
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
     * The scope of the grids' UI settings: every view of an object reads the object's own, under
     * the workspace's and the app's (docs/settings.md). It is the id of its default grid.
     */
    public static function settingsScope(ObjectDefinitionDto $object): string
    {
        return self::gridId($object);
    }

    /**
     * The UI settings a view says itself: they win over the stored ones, being more specific.
     *
     * @return array<string, int|string|bool> setting => value
     */
    public static function pinnedSettings(?ViewDefinitionDto $view): array
    {
        $grid = $view?->grid;

        return array_filter([
            'page_size' => $grid?->pageSize,
            'renderer' => match ($grid?->board?->isDefault) {
                true => 'board',
                false => 'table',
                null => null,
            },
        ], static fn (int|string|null $value): bool => null !== $value) + ($grid->options ?? []);
    }

    /**
     * @param ViewDefinitionDto|null $view             a grid view; null for one column per field
     * @param list<RecordActionLink> $selectionActions what the user may do on a selection (other
     *                                                 modules' actions): the selection column and
     *                                                 the bulk bar, a button each
     * @param bool                   $settings         false: without the UI settings (a preview)
     */
    public function create(ObjectDefinitionDto $object, ?ViewDefinitionDto $view = null, array $selectionActions = [], bool $settings = true): Gridview
    {
        $hidden = $this->fieldAccess->unreadable($object);
        $grid = null === $view?->grid ? null : self::readable($view->grid, $hidden);
        $dataProvider = [
            'dataSource' => $this->source,
            'model' => ['object' => $object->name],
            'identifier' => 'id',
            'pagination' => ['defaultPageSize' => $grid->pageSize ?? GridViewDto::DEFAULT_PAGE_SIZE],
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
            if (null !== $grid->board?->totalField) {
                $dataProvider['model'][RecordGridSourceInterface::LANE_TOTAL] = ['field' => $grid->board->totalField, 'by' => $grid->board->totalBy];
            }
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
                $columns[] = $this->column($object, $field, $this->fieldTypes->get($field->type)->widget($field->settings))->label($field->label)->visible(false)->filterBar(false);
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
        // On a narrow screen (the "responsive" setting) the last ones fold first and the first never,
        // unless the view says otherwise.
        foreach ($columns as $position => $column) {
            $column->priority($grid?->columns[$position]->priority ?? $position);
        }
        $columns[] = $this->actions($object);
        if ([] !== $selectionActions) {
            array_unshift($columns, CheckboxColumn::new());
        }

        $pinned = $settings ? $this->gridOptions->offered(self::pinnedSettings($view)) : [];
        $scope = $settings ? self::settingsScope($object) : null;

        return $this->builders->createGridviewBuilder()
            ->setId(self::gridId($object, $view))
            ->setUiSettingsScope($scope)
            ->setPinnedUiSettings($pinned)
            // Must precede setColumns(): column filters are registered on the search model.
            ->setSearchModel($this->searchModel)
            ->setDataProvider($dataProvider)
            ->setColumns($columns)
            ->setOptions($this->offered->choose($this->options($object, $view, $selectionActions, moves: true), $scope, $pinned))
            ->renderGridview();
    }

    /**
     * The grid options of an object, with every renderer it could have: RecordGridRenderers keeps
     * those to offer. Also handed to the form of the settings by RecordGridDescriptors: one
     * source, so its copy cannot drift from the real grid.
     *
     * @param list<RecordActionLink> $selectionActions see create()
     * @param bool                   $moves            the cards of the board may move: not told to the
     *                                                 settings, which have no use for its token
     *
     * @return array<string, mixed>
     */
    public function options(ObjectDefinitionDto $object, ?ViewDefinitionDto $view = null, array $selectionActions = [], bool $moves = false): array
    {
        // A view other than the default one has a page (and an export) of its own.
        $named = null !== $view && !$view->isDefault;
        $layout = ['toolbar' => self::TOOLBAR];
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
                'renderer' => $this->renderers($object, $view, $moves),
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
            // Nor among the filters above a board: they are of what its cards show.
            $config->visible(false)->filterBar(false);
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

        return new GridViewDto($columns, $sort, $grid->pageSize, self::readableBoard($grid->board, $hidden), $grid->options);
    }

    /**
     * No board without its lanes; no totals without the number, nor without what tells the amounts
     * apart: they would be added up across the currencies.
     *
     * @param array<string, true> $hidden the fields the user may not read
     */
    private static function readableBoard(?GridBoardDto $board, array $hidden): ?GridBoardDto
    {
        if (null === $board || isset($hidden[$board->groupBy])) {
            return null;
        }
        $total = null !== $board->totalField && !isset($hidden[$board->totalField]) && (null === $board->totalBy || !isset($hidden[$board->totalBy]));

        return new GridBoardDto($board->groupBy, $board->title, $total ? $board->totalField : null, $total ? $board->totalBy : null, $board->isDefault);
    }

    /**
     * The ways to draw the records: a table, cards led by the first column, a list, the board of a
     * view that has one.
     *
     * @return array{default: string, map: array<string, array<string, mixed>>}
     */
    private function renderers(ObjectDefinitionDto $object, ?ViewDefinitionDto $view, bool $moves): array
    {
        $hidden = $this->fieldAccess->unreadable($object);
        $grid = null === $view?->grid ? null : self::readable($view->grid, $hidden);
        $title = null;
        if (null !== $grid) {
            $title = array_find($grid->columns, static fn (GridColumnDto $column): bool => !$column->hidden)?->key;
        } else {
            $title = array_find($object->fields, fn (FieldDefinitionDto $field): bool => !$field->isSystem && !isset($hidden[$field->name]) && !$this->fieldTypes->get($field->type)->isWriteOnly())?->name;
        }
        $board = null === $grid ? null : $this->board($object, $grid, $moves);

        return ['default' => 'table', 'map' => [
            'table' => [],
            'card' => null === $title ? [] : ['titleField' => $title],
            'list' => [],
        ] + (null === $board ? [] : ['board' => $board])];
    }

    /**
     * The board of a grid view: a lane per value of the field, in their order, with the tones the
     * view gives them as badges.
     *
     * @param GridViewDto $grid as the user may see it
     *
     * @return array<string, mixed>|null its options; null without a board
     */
    private function board(ObjectDefinitionDto $object, GridViewDto $grid, bool $moves): ?array
    {
        if (null === $grid->board) {
            return null;
        }
        $field = $object->field($grid->board->groupBy);
        $column = $grid->column($field->name);
        $tones = 'badge' === $column?->renderer && \is_array($column->options['tones'] ?? null) ? $column->options['tones'] : [];
        $lanes = [];
        foreach ($this->fieldTypes->get($field->type)->widget($field->settings)->choices() as $value => $label) {
            $lanes[] = ['value' => (string) $value, 'label' => $label, 'tone' => $tones[$value] ?? 'neutral'];
        }
        if ([] === $lanes) {
            return null;
        }
        // The title of the view, unless its column is one the user may not read.
        $titles = array_map(
            static fn (GridColumnDto $one): string => $one->key,
            array_filter($grid->columns, static fn (GridColumnDto $one): bool => !$one->hidden && $one->key !== $field->name),
        );
        $title = null !== $grid->board->title && null !== $grid->column($grid->board->title) ? $grid->board->title : (array_values($titles)[0] ?? null);

        return ['laneField' => $field->name, 'lanes' => $lanes] + (null === $title ? [] : ['titleField' => $title]) + ($moves ? $this->moves($object, $field) : []);
    }

    /**
     * Lets the cards change lane, for a user who may change its field on some record of the
     * object: on which ones is told when a card is moved (RecordMoveController).
     *
     * @return array<string, mixed>
     */
    private function moves(ObjectDefinitionDto $object, FieldDefinitionDto $field): array
    {
        if (!$this->access->canRecords($object->name, RecordAction::Update) || !$this->fieldAccess->canWrite($object, $field, false)) {
            return [];
        }

        return ['move' => [
            'url' => $this->urls->generate('record_move', ['object' => $object->name, 'field' => $field->name]),
            'token' => $this->csrf->getToken(RecordMoveController::CSRF)->getValue(),
        ]];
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
        $linked = $row[$field->name.RecordGridSourceInterface::LABEL_SUFFIX] ?? null;

        return RecordValueText::of($widget, $row[$field->name] ?? null, $formats, \is_string($linked) ? $linked : null);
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
        $when = static fn (mixed $value): string => RecordValueText::when($widget, $value, $formats);
        $number = static fn (mixed $value): string => is_numeric($value) ? $formats->number($value, RecordValueText::decimals($widget)) : '';
        $dateFilter = ['type' => FilterType::Date->value, 'clientOptions' => ['altFormat' => $formats->pickerDateFormat(), 'firstDayOfWeek' => $formats->firstDayOfWeek()]];

        return match ($widget->kind) {
            WidgetKind::Text, WidgetKind::Textarea => TextColumn::new($name)->filterText(),
            WidgetKind::Email => EmailColumn::new($name)->filterText(),
            WidgetKind::Url => UrlColumn::new($name)->filterText(),
            WidgetKind::Tel => TelColumn::new($name)->filterText(),
            WidgetKind::Password => throw new \LogicException(\sprintf('Field "%s" is write-only: it has no grid column.', $name)),
            // The formatter only writes the number the user's way: Excel gets the number itself.
            WidgetKind::Integer, WidgetKind::Number => NumberColumn::new($name)->decimals(RecordValueText::decimals($widget))->formatter($number)->exportRaw()->filterNumber(),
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
            WidgetKind::Tags => $this->tagsFilter($object, $field, $widget, TextColumn::new($name)->value(static fn (array $row): Markup => TagBadges::render($row[$name] ?? null))),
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

    /**
     * Edit, after a link to the view of each form about the object: "View" for the only one, else
     * the name of each.
     */
    private function actions(ObjectDefinitionDto $object): ActionColumn
    {
        $forms = $this->formPages->of($object->name);
        $views = [];
        foreach ($forms as $form) {
            $label = 1 === \count($forms) ? $this->translator->trans('form.view.open') : $form->label;
            $views['view_'.$form->name] = new ActionButton(function (array $row) use ($form, $label): string {
                $id = $row['id'] ?? null;

                return \is_string($id) ? \sprintf(
                    '<a href="%s" data-turbo-frame="_top">%s</a>',
                    htmlspecialchars($this->urls->generate('form_show', ['form' => $form->name, 'id' => $id]), \ENT_QUOTES),
                    htmlspecialchars($label, \ENT_QUOTES),
                ) : '';
            });
        }
        $edit = new ActionButton(function (array $row) use ($object): string {
            $id = $row['id'] ?? null;
            if (!\is_string($id)) {
                return '';
            }
            $url = $this->urls->generate('record_edit', ['object' => $object->name, 'id' => $id]);

            return \sprintf('<a href="%s" data-turbo-frame="_top">%s</a>', htmlspecialchars($url, \ENT_QUOTES), htmlspecialchars($this->translator->trans('form.view.edit'), \ENT_QUOTES));
        });

        return ActionColumn::new()->label(false)->layout(implode(' ', array_map(static fn (string $name): string => '{'.$name.'}', [...array_keys($views), 'edit'])))->buttons([...$views, 'edit' => $edit]);
    }
}
