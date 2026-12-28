<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Dashboard\Domain\Model\FieldPath;
use App\Module\Dashboard\Domain\Model\PeriodKey;
use App\Module\Dashboard\Domain\Model\PeriodPreset;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Model\TileFilter;
use App\Module\Dashboard\Domain\Model\TileType;
use App\Module\Dashboard\Domain\Model\TileValue;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Contract\Dto\RecordAggregates;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGroup;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordMeasure;
use App\Module\Record\Contract\Dto\RecordSearchResult;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordTextsInterface;
use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Shared\Message\Message;
use App\Shared\Spreadsheet\Sheet;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reads the records behind a tile, with the rights of whoever looks at it: the object's read
 * permission is checked here; the records in their scope and the fields they may read, by the
 * Record module's search.
 */
final readonly class DashboardTiles
{
    /** The field types whose values a dashboard never shows. */
    public const array NOT_SHOWN = ['password', 'file'];

    /** The most records behind() lists. */
    private const int MAX_BEHIND = 100;
    private const int COLUMNS_BEHIND = 6;
    /** The most rows sheet() gives. */
    public const int MAX_EXPORTED = 10_000;

    public function __construct(
        // The labels in the reader's language.
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private FieldAccessInterface $fields,
        private DashboardFields $dashboardFields,
        private RecordFinderInterface $finder,
        private RecordTextsInterface $texts,
        private RuleVariablesInterface $variables,
        private FormatsInterface $formats,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<RecordFilter> $page what the filters of the page ask of the object's records
     *
     * @throws TileUnavailable
     */
    public function show(TileDefinition $tile, array $page = []): TileContent
    {
        $this->assertReadable($tile);
        try {
            return $this->read($tile, $page);
        } catch (InvalidRecordSearch $e) {
            throw new TileUnavailable($e->getMessage(), $e);
        }
    }

    /**
     * The tile's rows as a table to download: as it shows them and in its order, but all of them,
     * whatever its limit, and its numbers as numbers. Without the total, a row as any other for who
     * reads the file.
     *
     * @param list<RecordFilter> $page
     *
     * @throws TileUnavailable
     */
    public function sheet(TileDefinition $tile, array $page = []): Sheet
    {
        $content = $this->show($tile->limitedTo(self::MAX_EXPORTED), $page);

        return new Sheet(
            array_column($content->columns, 'label'),
            array_map(static fn (array $row): array => array_map(static fn (string $cell, ?float $number): string|float => $number ?? $cell, $row['cells'], $row['numbers']), $content->rows),
        );
    }

    /**
     * The tile's content whether or not the object's records may be read: to check a definition
     * before it is saved, its content thrown away.
     *
     * @param list<RecordFilter> $page
     *
     * @throws InvalidRecordSearch what the tile asks makes no sense for its fields
     * @throws TileUnavailable
     */
    public function read(TileDefinition $tile, array $page = []): TileContent
    {
        $object = $this->objectOf($tile);
        $filters = [...$this->filters($tile), ...$page];

        return match ($tile->type) {
            TileType::Number => $this->number($object, $tile, $filters),
            TileType::Table => $this->table($object, $tile, $filters),
            TileType::Records => $this->records($object, $tile, $filters),
            TileType::Bar, TileType::Line, TileType::Pie => $this->chart($object, $tile, $filters),
        };
    }

    /**
     * The records behind a tile, or behind one of its rows, bars, points or slices: those it
     * counts, the first MAX_BEHIND of them.
     *
     * @param list<RecordFilter> $page
     * @param string|null        $group  a row's "group" (TileContent); empty for the records without a
     *                                   value; null for all of the tile's
     * @param string|null        $series of the group, those of one series alone; as the group
     *
     * @throws TileUnavailable
     */
    public function behind(TileDefinition $tile, array $page, ?string $group, ?string $series = null): TileContent
    {
        $this->assertReadable($tile);
        $object = $this->objectOf($tile);
        $filters = [...$this->filters($tile), ...$page];
        try {
            $names = [];
            $groupings = [
                [$group, null === $group || null === $tile->groupBy ? null : $this->grouping($object, $tile)],
                [$series, null === $series || null === $tile->splitBy ? null : $this->splitting($object, $tile)],
            ];
            foreach ($groupings as [$key, $grouping]) {
                if (null !== $key && null !== $grouping) {
                    $filters = [...$filters, ...$this->inGroup($grouping, $key)];
                    $names[] = $this->groupNames($object, $grouping, [new RecordGroup($this->groupValue($object, $grouping, $key), 0, [])])[0];
                }
            }
            $list = new TileDefinition(TileType::Records, $tile->label, $tile->object, [], 12, fields: $this->columnsBehind($object, $tile), sort: TileType::Records === $tile->type ? $tile->sort : null, descending: $tile->descending, limit: self::MAX_BEHIND);
            $content = $this->records($object, $list, $filters);
        } catch (InvalidRecordSearch $e) {
            throw new TileUnavailable($e->getMessage(), $e);
        }

        return new TileContent($content->object, $content->objectLabel, columns: $content->columns, rows: $content->rows, records: $content->records, more: $content->more, group: [] === $names ? null : implode(' · ', $names));
    }

    /** Whether the reader may read the records the tile is about. */
    public function isReadable(TileDefinition $tile): bool
    {
        try {
            $this->assertReadable($tile);
        } catch (TileUnavailable) {
            return false;
        }

        return $this->metadata->hasObject($tile->object);
    }

    /**
     * The object's read permission, and that of the objects whose fields the tile reads through a
     * relation: without it every value of theirs would be none, which is not what the tile says.
     *
     * @throws TileUnavailable
     */
    private function assertReadable(TileDefinition $tile): void
    {
        $objects = [$tile->object];
        foreach ($tile->paths() as $path) {
            $objects[] = $this->dashboardFields->holder($tile->object, $path)->name ?? $tile->object;
        }
        foreach (array_unique($objects) as $object) {
            if ($this->metadata->hasObject($object) && !$this->access->canRecords($object, RecordAction::Read)) {
                throw new TileUnavailable(new Message('dashboard.no_right', 'the records of "%object%" can\'t be read', ['object' => $object]));
            }
        }
    }

    /**
     * @throws TileUnavailable
     */
    private function objectOf(TileDefinition $tile): ObjectDefinitionDto
    {
        return $this->metadata->hasObject($tile->object)
            ? $this->metadata->getObject($tile->object)
            : throw new TileUnavailable(new Message('dashboard.object_gone', 'there is no object "%object%" any more', ['object' => $tile->object]));
    }

    /**
     * @param list<RecordFilter> $filters
     */
    private function number(ObjectDefinitionDto $object, TileDefinition $tile, array $filters): TileContent
    {
        $total = $this->finder->aggregate($object->name, $filters, self::measures($tile))->total;

        return new TileContent($object->name, $object->labelPlural, $this->valueText($object, $tile->values[0], $total), records: $total->count);
    }

    /**
     * @param list<RecordFilter> $filters
     */
    private function table(ObjectDefinitionDto $object, TileDefinition $tile, array $filters): TileContent
    {
        $grouping = $this->grouping($object, $tile);
        $found = $this->finder->aggregate($object->name, $filters, self::measures($tile), $grouping);

        return $this->grouped($object, $tile, $grouping, $found, $found->groups, $found->more);
    }

    /**
     * @param list<RecordFilter> $filters
     */
    private function chart(ObjectDefinitionDto $object, TileDefinition $tile, array $filters): TileContent
    {
        $measured = $tile->values[0]->field;
        if (null !== $measured && $object->hasField($measured) && $this->dashboardFields->isDate($object->field($measured))) {
            throw new InvalidRecordSearch(\sprintf('"%s" is a date: a chart draws numbers.', $measured));
        }
        $grouping = $this->grouping($object, $tile);
        if (TileType::Line === $tile->type && null === $grouping->period) {
            throw new InvalidRecordSearch(\sprintf('"%s" is no date: a line goes along the periods of one.', $tile->groupBy));
        }
        $found = $this->finder->aggregate($object->name, $filters, self::measures($tile), $grouping);
        if (TileType::Pie === $tile->type) {
            return $this->pie($object, $tile, $grouping, $found);
        }

        [$groups, $more] = null !== $grouping->period && null === $tile->sort ? self::timeline($grouping, $found) : [$found->groups, $found->more];
        $content = $this->grouped($object, $tile, $grouping, $found, $groups, $more);
        if (null !== $tile->splitBy) {
            return $this->split($object, $tile, $filters, $grouping, $found, $groups, $content);
        }
        $points = [];
        foreach ($groups as $i => $group) {
            // The records without a date have no place among the periods: the table tells them.
            if (null !== $grouping->period && null === $group->value) {
                continue;
            }
            $row = $content->rows[$i];
            $points[] = ['label' => $row['cells'][0], 'value' => self::figure($tile, $group), 'text' => $row['cells'][1], 'group' => $row['group'], 'slot' => null];
        }

        return [] === $points ? $content : $content->withChart(new TileChart($this->valueLabel($object, $tile->values[0]), null === $grouping->period, $points));
    }

    /**
     * The chart with a series for each value of a second field: in the table a column each, before
     * that of the whole. The values of the largest series are read one series at a time, each as a
     * tile filtered on it would be; a count or a sum has the rest as one more, "Others", which the
     * averages and the like can't tell.
     *
     * @param list<RecordFilter> $filters
     * @param list<RecordGroup>  $groups  those shown
     * @param TileContent        $content theirs, without the series
     *
     * @throws InvalidRecordSearch
     */
    private function split(ObjectDefinitionDto $object, TileDefinition $tile, array $filters, RecordGrouping $grouping, RecordAggregates $found, array $groups, TileContent $content): TileContent
    {
        $splitting = $this->splitting($object, $tile);
        $all = $this->finder->aggregate($object->name, $filters, self::measures($tile), $splitting);
        $parts = $all->groups;
        $slots = $this->slots($object, FieldPath::parse($tile->splitBy ?? ''), $parts);
        if (null !== $slots) {
            array_multisort($slots, $parts);
        }

        $columns = [];
        foreach ($this->groupNames($object, $splitting, $parts) as $i => $name) {
            $key = self::groupKey($parts[$i]);
            $columns[] = ['label' => $name, 'slot' => $slots[$i] ?? $i + 1, 'key' => $key, 'total' => $parts[$i], 'groups' => $this->inSeries($object, $tile, [...$filters, ...$this->inGroup($splitting, $key)], $grouping, $found, $groups)];
        }
        if ($all->more && self::addsUp($tile)) {
            $rest = [];
            foreach ($groups as $group) {
                $key = self::groupKey($group);
                $rest[$key] = self::without($tile, $group, array_map(static fn (array $column): ?RecordGroup => $column['groups'][$key] ?? null, $columns));
            }
            $columns[] = ['label' => $this->translator->trans('dashboard.other'), 'slot' => TileChart::OTHER, 'key' => null, 'total' => self::without($tile, $all->total, $parts), 'groups' => $rest];
        }

        $rows = $points = [];
        $values = array_fill(0, \count($columns), []);
        $stacked = TileType::Bar === $tile->type && self::addsUp($tile);
        foreach ($groups as $i => $group) {
            $row = $content->rows[$i];
            // As in a chart without series, the records without a date are in the table alone.
            $drawn = null === $grouping->period || null !== $group->value;
            $cells = $numbers = $links = [];
            foreach ($columns as $c => $column) {
                $part = $column['groups'][self::groupKey($group)] ?? new RecordGroup($group->value, 0, []);
                $cells[] = $text = $this->valueText($object, $tile->values[0], $part);
                $numbers[] = $number = self::figure($tile, $part);
                $links[] = $link = 0 === $part->count ? null : $column['key'];
                if ($drawn) {
                    $values[$c][] = ['value' => $number, 'text' => $text, 'series' => $link];
                    $stacked = $stacked && $number >= 0;
                }
            }
            if ($drawn) {
                $points[] = ['label' => $row['cells'][0], 'value' => self::figure($tile, $group), 'text' => $row['cells'][1], 'group' => $row['group'], 'slot' => null];
            }
            $rows[] = ['record' => null, 'group' => $row['group'], 'slot' => null, 'cells' => [$row['cells'][0], ...$cells, $row['cells'][1]], 'numbers' => [null, ...$numbers, $row['numbers'][1] ?? null], 'series' => [null, ...$links, null]];
        }
        $series = array_map(static fn (array $column, array $of): array => ['label' => $column['label'], 'slot' => $column['slot'], 'values' => $of], $columns, $values);

        return new TileContent(
            $content->object,
            $content->objectLabel,
            columns: [$content->columns[0], ...array_map(static fn (array $column): array => ['label' => $column['label'], 'numeric' => true], $columns), $content->columns[1]],
            rows: $rows,
            totals: [...array_map(fn (array $column): string => $this->valueText($object, $tile->values[0], $column['total']), $columns), ...$content->totals],
            records: $content->records,
            more: $content->more,
            chart: [] === $points || [] === $series ? null : new TileChart($this->valueLabel($object, $tile->values[0]), null === $grouping->period, $points, $series, $this->fieldLabel($object, FieldPath::parse($tile->splitBy ?? '')), $stacked),
        );
    }

    /**
     * One series: its value in each of the groups shown where it has records.
     *
     * @param list<RecordFilter> $filters the tile's, with that of the series
     * @param list<RecordGroup>  $groups
     *
     * @return array<string, RecordGroup> by groupKey()
     *
     * @throws InvalidRecordSearch
     */
    private function inSeries(ObjectDefinitionDto $object, TileDefinition $tile, array $filters, RecordGrouping $grouping, RecordAggregates $found, array $groups): array
    {
        $whole = new RecordGrouping($grouping->field, $grouping->period, $grouping->timezone, RecordGrouping::BY_GROUP, true, self::MAX_EXPORTED, $grouping->via);
        $searches = [$filters];
        if (null === $grouping->period && $found->more) {
            // A field of any number of values: those shown alone, which the largest of the series may not be.
            $keys = array_map(self::groupKey(...), $groups);
            $searches = [[...$filters, new RecordFilter($grouping->field, 'in', array_values(array_diff($keys, [''])), $grouping->via)]];
            if (\in_array('', $keys, true)) {
                $searches[] = [...$filters, new RecordFilter($grouping->field, 'empty', via: $grouping->via)];
            }
        }
        $values = [];
        foreach ($searches as $search) {
            foreach ($this->finder->aggregate($object->name, $search, self::measures($tile), $whole)->groups as $group) {
                $values[self::groupKey($group)] = $group;
            }
        }

        return $values;
    }

    /** Whether the values of the parts add up to that of the whole. */
    private static function addsUp(TileDefinition $tile): bool
    {
        return \in_array($tile->values[0]->function, [TileValue::COUNT, 'sum'], true);
    }

    /**
     * What is left of a group without some of its parts, for a value that adds up.
     *
     * @param list<RecordGroup|null> $parts
     */
    private static function without(TileDefinition $tile, RecordGroup $whole, array $parts): RecordGroup
    {
        $parts = array_filter($parts);
        $count = $whole->count - array_sum(array_map(static fn (RecordGroup $part): int => $part->count, $parts));
        $rest = (self::figure($tile, $whole) ?? 0.0) - array_sum(array_map(static fn (RecordGroup $part): float => self::figure($tile, $part) ?? 0.0, $parts));
        $measure = self::measure($tile->values[0]);

        // Rounded: a sum of floats has crumbs, and none of them is a value below zero.
        return new RecordGroup($whole->value, $count, null === $measure ? [] : [$measure->key() => number_format(round($rest, 6) + 0.0, 6, '.', '')]);
    }

    /**
     * How the tile splits its records in series: the largest, by their value where it adds up, by
     * their records otherwise; all of them where each has a color of its own.
     *
     * @throws InvalidRecordSearch
     */
    private function splitting(ObjectDefinitionDto $object, TileDefinition $tile): RecordGrouping
    {
        $path = FieldPath::parse($tile->splitBy ?? '');
        $field = $this->dashboardFields->find($object->name, $path) ?? throw new InvalidRecordSearch(\sprintf('Object "%s" has no field "%s".', $object->name, $tile->splitBy));
        if ($this->dashboardFields->isDate($field)) {
            throw new InvalidRecordSearch(\sprintf('"%s" is a date: the series are the values of another field.', $tile->splitBy));
        }
        $options = \count($this->dashboardFields->choices($field));

        return new RecordGrouping(
            $path->field,
            sort: self::addsUp($tile) ? $tile->values[0]->key() : RecordGrouping::BY_COUNT,
            limit: $options > 0 && $options < TileType::Pie->maxLimit() ? TileType::Pie->maxLimit() : TileType::Pie->defaultLimit(),
            via: $path->via,
        );
    }

    /**
     * The periods in the order of time, those without records among them: left out, a line would
     * join two distant ones as if nothing were missing. At most the tile's limit, the latest ones.
     *
     * @return array{list<RecordGroup>, bool} the groups, and whether some are left out
     */
    private static function timeline(RecordGrouping $grouping, RecordAggregates $found): array
    {
        $dated = $undated = [];
        foreach ($found->groups as $group) {
            if (\is_string($group->value)) {
                $dated[$group->value] = $group;
            } else {
                $undated[] = $group;
            }
        }
        $keys = array_map(strval(...), array_keys($dated));
        if ([] === $keys) {
            return [$found->groups, $found->more];
        }
        $shown = PeriodKey::back((string) $grouping->period, min($keys), max($keys), $grouping->limit);
        $groups = array_map(static fn (string $key): RecordGroup => $dated[$key] ?? new RecordGroup($key, 0, []), array_reverse($shown));

        return [[...$groups, ...$undated], $found->more || [] !== array_diff($keys, $shown)];
    }

    /**
     * The largest groups, and the rest as one slice. Values below zero are no part of a whole: then
     * the table alone.
     */
    private function pie(ObjectDefinitionDto $object, TileDefinition $tile, RecordGrouping $grouping, RecordAggregates $found): TileContent
    {
        $groups = $found->groups;
        $slots = $this->slots($object, FieldPath::parse($tile->groupBy ?? ''), $groups);
        if (null !== $slots) {
            // In the order of the options, so that each keeps its color and its neighbors.
            array_multisort($slots, $groups);
        }
        $content = $this->grouped($object, $tile, $grouping, $found, $groups, false);
        $figures = array_map(static fn (RecordGroup $group): float => self::figure($tile, $group) ?? 0.0, $groups);
        $total = self::figure($tile, $found->total) ?? 0.0;
        $other = $found->more ? round($total - array_sum($figures), 6) : 0.0;
        $drawn = $total > 0 && $other >= 0 && !array_any($figures, static fn (float $figure): bool => $figure < 0);
        $share = fn (float $figure): string => $drawn ? $this->formats->current()->number(100 * $figure / $total, 1).'%' : '';

        $rows = $points = [];
        foreach ($content->rows as $i => $row) {
            $slot = $slots[$i] ?? $i + 1;
            $rows[] = ['record' => null, 'group' => $row['group'], 'slot' => $drawn ? $slot : null, 'cells' => [...$row['cells'], $share($figures[$i])], 'numbers' => [...$row['numbers'], $drawn ? round(100 * $figures[$i] / $total, 1) : null]];
            $points[] = ['label' => $row['cells'][0], 'value' => $figures[$i], 'text' => $row['cells'][1], 'group' => $row['group'], 'slot' => $slot];
        }
        if ($found->more) {
            $count = $found->total->count - array_sum(array_map(static fn (RecordGroup $group): int => $group->count, $groups));
            $measure = self::measure($tile->values[0]);
            $rest = new RecordGroup(null, $count, null === $measure ? [] : [$measure->key() => number_format($other, 6, '.', '')]);
            $cells = [$this->translator->trans('dashboard.other'), $this->valueText($object, $tile->values[0], $rest)];
            $rows[] = ['record' => null, 'group' => null, 'slot' => $drawn ? TileChart::OTHER : null, 'cells' => [...$cells, $share($other)], 'numbers' => [null, $other, $drawn ? round(100 * $other / $total, 1) : null]];
            $points[] = ['label' => $cells[0], 'value' => $other, 'text' => $cells[1], 'group' => null, 'slot' => TileChart::OTHER];
        }

        return new TileContent(
            $content->object,
            $content->objectLabel,
            columns: [...$content->columns, ['label' => $this->translator->trans('dashboard.share'), 'numeric' => true]],
            rows: $rows,
            totals: [...$content->totals, $share($total)],
            records: $content->records,
            chart: $drawn ? new TileChart($this->valueLabel($object, $tile->values[0]), false, $points) : null,
        );
    }

    /**
     * The color of each slice or series, from 1, where the field has few enough options for each to have its
     * own, whatever the filters leave: that of its place among them, the records without a value
     * after the last. Null where they take the colors as they come.
     *
     * @param list<RecordGroup> $groups
     *
     * @return list<int>|null
     */
    private function slots(ObjectDefinitionDto $object, FieldPath $path, array $groups): ?array
    {
        $field = $this->dashboardFields->find($object->name, $path);
        $options = null === $field ? [] : array_map(strval(...), array_keys($this->dashboardFields->choices($field)));
        if ([] === $options || \count($options) >= TileType::Pie->maxLimit()) {
            return null;
        }
        $slots = [];
        foreach ($groups as $group) {
            $place = null === $group->value ? \count($options) : array_search(self::groupKey($group), $options, true);
            // A value that is no option any more: no color is known for it.
            if (false === $place) {
                return null;
            }
            $slots[] = $place + 1;
        }

        return $slots;
    }

    /**
     * The tile's groups as rows, with the total over every record.
     *
     * @param list<RecordGroup> $groups
     */
    private function grouped(ObjectDefinitionDto $object, TileDefinition $tile, RecordGrouping $grouping, RecordAggregates $found, array $groups, bool $more): TileContent
    {
        $names = $this->groupNames($object, $grouping, $groups);
        $rows = [];
        foreach ($groups as $i => $group) {
            $rows[] = ['record' => null, 'group' => 0 === $group->count ? null : self::groupKey($group), 'slot' => null, 'cells' => [$names[$i], ...$this->valueTexts($object, $tile, $group)], 'numbers' => [null, ...array_map(static fn (TileValue $value): ?float => self::numberOf($value, $group), $tile->values)]];
        }

        return new TileContent(
            $object->name,
            $object->labelPlural,
            columns: [
                ['label' => $this->fieldLabel($object, FieldPath::parse($tile->groupBy ?? '')), 'numeric' => false],
                ...array_map(fn (TileValue $value): array => ['label' => $this->valueLabel($object, $value), 'numeric' => true], $tile->values),
            ],
            rows: $rows,
            totals: $this->valueTexts($object, $tile, $found->total),
            records: $found->total->count,
            more: $more,
        );
    }

    /**
     * How the tile groups its records. Without a sort: the latest periods, or the largest groups,
     * by what a chart draws.
     *
     * @throws InvalidRecordSearch
     */
    private function grouping(ObjectDefinitionDto $object, TileDefinition $tile): RecordGrouping
    {
        $path = FieldPath::parse($tile->groupBy ?? '');
        $field = $this->dashboardFields->find($object->name, $path) ?? throw new InvalidRecordSearch(\sprintf('Object "%s" has no field "%s".', $object->name, $tile->groupBy));
        $period = $tile->period ?? ($this->dashboardFields->isDate($field) ? 'month' : null);

        return new RecordGrouping(
            $path->field,
            $period,
            $this->formats->current()->zone()->getName(),
            $tile->sort ?? match (true) {
                null !== $period && TileType::Pie !== $tile->type => RecordGrouping::BY_GROUP,
                $tile->type->isChart() => $tile->values[0]->key(),
                default => RecordGrouping::BY_COUNT,
            },
            null === $tile->sort || $tile->descending,
            $tile->limit,
            $path->via,
        );
    }

    /**
     * @param list<RecordGroup> $groups
     *
     * @return list<string>
     */
    private function groupNames(ObjectDefinitionDto $object, RecordGrouping $grouping, array $groups): array
    {
        $texts = $this->texts->ofGroups($object, $grouping, $groups);
        $names = [];
        foreach ($groups as $i => $group) {
            $names[] = match (true) {
                \is_bool($group->value) => $this->translator->trans($group->value ? 'dashboard.yes' : 'dashboard.no'),
                null === $group->value => $this->translator->trans('dashboard.none'),
                default => $texts[$i] ?? '',
            };
        }

        return $names;
    }

    /** A group as behind() takes it: no value is an empty text, which no group has. */
    private static function groupKey(RecordGroup $group): string
    {
        return \is_bool($group->value) ? ($group->value ? 'true' : 'false') : (string) $group->value;
    }

    /**
     * groupKey() back to the value, for its name.
     */
    private function groupValue(ObjectDefinitionDto $object, RecordGrouping $grouping, string $key): string|bool|null
    {
        $field = $this->dashboardFields->find($object->name, new FieldPath($grouping->field, $grouping->via));
        $isYesNo = null !== $field && ['true', 'false'] === array_keys($this->dashboardFields->choices($field));

        return '' === $key ? null : ($isYesNo ? 'true' === $key : $key);
    }

    /**
     * What makes a record one of the group.
     *
     * @return list<RecordFilter>
     *
     * @throws InvalidRecordSearch
     */
    private function inGroup(RecordGrouping $grouping, string $key): array
    {
        if ('' === $key) {
            return [new RecordFilter($grouping->field, 'empty', via: $grouping->via)];
        }
        if (null === $grouping->period) {
            return [new RecordFilter($grouping->field, 'eq', $key, $grouping->via)];
        }
        [$from, $until] = PeriodKey::range($grouping->period, $key, $this->formats->current()->zone())
            ?? throw new InvalidRecordSearch(\sprintf('"%s" is no %s.', $key, $grouping->period));

        return [new RecordFilter($grouping->field, 'gte', $from, $grouping->via), new RecordFilter($grouping->field, 'lt', $until, $grouping->via)];
    }

    /**
     * The columns for the records behind a tile: a list's own; else what names a record, what the
     * tile is about, then the object's first fields.
     *
     * @return list<string>
     */
    private function columnsBehind(ObjectDefinitionDto $object, TileDefinition $tile): array
    {
        if ([] !== $tile->fields) {
            return $tile->fields;
        }
        $shown = array_filter($object->fields, static fn (FieldDefinitionDto $field): bool => !\in_array($field->type, self::NOT_SHOWN, true));
        $names = [
            $object->labelField ?? array_key_first($shown),
            ...array_map(static fn (FieldPath $path): string => $path->via ?? $path->field, $tile->paths()),
            ...array_keys(array_intersect_key($shown, $object->ownFields())),
        ];
        // A column the reader may not read is left out by records(): it takes no other's place here.
        $readable = array_filter($names, fn (?string $name): bool => null !== $name && isset($shown[$name]) && $this->fields->canRead($object, $shown[$name]));

        return \array_slice(array_values(array_unique($readable)), 0, self::COLUMNS_BEHIND);
    }

    /**
     * @param list<RecordFilter> $filters
     */
    private function records(ObjectDefinitionDto $object, TileDefinition $tile, array $filters): TileContent
    {
        // A column the reader may not read is left out, as in a grid.
        $shown = array_values(array_filter($tile->fields, fn (string $name): bool => $object->hasField($name) && $this->fields->canRead($object, $object->field($name))));
        if ([] === $shown) {
            throw new TileUnavailable(new Message('dashboard.no_field', 'none of its fields can be read'));
        }
        $found = $this->found($object, $tile, $filters);
        $texts = $this->texts->ofRecords($object, $found->records, $shown);
        $numbers = array_filter($shown, fn (string $name): bool => $this->dashboardFields->isNumber($object->field($name)));
        $rows = [];
        foreach ($found->records as $i => $record) {
            $rows[] = [
                'record' => $record->id,
                'group' => null,
                'slot' => null,
                'cells' => array_map(static fn (string $name): string => $texts[$i][$name] ?? '', $shown),
                'numbers' => array_map(static fn (string $name): ?float => \in_array($name, $numbers, true) && is_numeric($record->values[$name] ?? null) ? (float) $record->values[$name] : null, $shown),
            ];
        }

        return new TileContent(
            $object->name,
            $object->labelPlural,
            columns: array_map(static fn (string $name): array => ['label' => $object->field($name)->label, 'numeric' => 'number' === $object->field($name)->type], $shown),
            rows: $rows,
            records: $found->total,
            more: $found->total > \count($rows),
        );
    }

    /**
     * The records in the tile's order; without one, the newest first: the ids follow the order the
     * records were created in. The search puts the records without a value first going down, and a
     * list of the largest would open with them: here they come last.
     *
     * @param list<RecordFilter> $filters
     */
    private function found(ObjectDefinitionDto $object, TileDefinition $tile, array $filters): RecordSearchResult
    {
        $sort = $tile->sort ?? 'id';
        $descending = null === $tile->sort || $tile->descending;
        if ('id' === $sort || !$descending) {
            return $this->finder->search($object->name, $filters, $sort, $descending, $tile->limit);
        }
        $valued = $this->finder->search($object->name, [...$filters, new RecordFilter($sort, 'not_empty')], $sort, true, $tile->limit);
        $empty = $this->finder->search($object->name, [...$filters, new RecordFilter($sort, 'empty')], 'id', true, $tile->limit);

        return new RecordSearchResult(\array_slice([...$valued->records, ...$empty->records], 0, $tile->limit), $valued->total + $empty->total);
    }

    /**
     * The filters with the variables' values and the periods' days, as they are now.
     *
     * @return list<RecordFilter>
     *
     * @throws TileUnavailable a variable without a value: left out, the filter would let through
     *                         records it is there to hold back
     */
    private function filters(TileDefinition $tile): array
    {
        $values = $this->variables->values();
        $resolve = static function (mixed $value) use ($values): mixed {
            $variable = TileFilter::variable($value);
            if (null === $variable) {
                return $value;
            }

            return $values->get($variable) ?? throw new TileUnavailable(new Message('dashboard.no_variable', 'the variable "$%variable%" has no value here', ['variable' => $variable]));
        };

        $filters = [];
        foreach ($tile->filters as $filter) {
            $path = FieldPath::parse($filter->field);
            if (TileFilter::PERIOD === $filter->operator && \is_string($filter->value)) {
                [$from, $until] = PeriodPreset::from($filter->value)->range($this->formats->current()->inZone($this->clock->now())->setTime(0, 0));
                $filters[] = new RecordFilter($path->field, 'gte', $from, $path->via);
                $filters[] = new RecordFilter($path->field, 'lt', $until, $path->via);
                continue;
            }
            $filters[] = new RecordFilter($path->field, $filter->operator, \is_array($filter->value) ? array_map($resolve, $filter->value) : $resolve($filter->value), $path->via);
        }

        return $filters;
    }

    /**
     * @return list<RecordMeasure>
     */
    private static function measures(TileDefinition $tile): array
    {
        return array_values(array_filter(array_map(self::measure(...), $tile->values)));
    }

    private static function measure(TileValue $value): ?RecordMeasure
    {
        return null === $value->field ? null : new RecordMeasure($value->function, $value->field);
    }

    /**
     * @return list<string>
     */
    private function valueTexts(ObjectDefinitionDto $object, TileDefinition $tile, RecordGroup $group): array
    {
        return array_map(fn (TileValue $value): string => $this->valueText($object, $value, $group), $tile->values);
    }

    private function valueText(ObjectDefinitionDto $object, TileValue $value, RecordGroup $group): string
    {
        $measure = self::measure($value);
        if (null === $measure) {
            return $this->formats->current()->number($group->count, 0);
        }

        // The sum of no records is zero; there is no average, least or greatest of none.
        return $this->texts->ofMeasure($object, $measure, $group->values[$measure->key()] ?? ('sum' === $measure->function ? 0 : null));
    }

    /**
     * The group's value as a chart draws it; null for none, where the least of no records is.
     */
    private static function figure(TileDefinition $tile, RecordGroup $group): ?float
    {
        return self::numberOf($tile->values[0], $group);
    }

    /** Null for no value, and for a date. */
    private static function numberOf(TileValue $value, RecordGroup $group): ?float
    {
        $measure = self::measure($value);
        if (null === $measure) {
            return (float) $group->count;
        }
        $measured = $group->values[$measure->key()] ?? ('sum' === $measure->function ? 0 : null);

        return is_numeric($measured) ? (float) $measured : null;
    }

    private function fieldLabel(ObjectDefinitionDto $object, FieldPath $path): string
    {
        $label = $this->dashboardFields->find($object->name, $path)->label ?? '';

        return null === $path->via ? $label : $object->field($path->via)->label.': '.$label;
    }

    private function valueLabel(ObjectDefinitionDto $object, TileValue $value): string
    {
        return null === $value->field
            ? $this->translator->trans('dashboard.value.count')
            : $this->translator->trans('dashboard.value.'.$value->function, ['%field%' => $object->field($value->field)->label]);
    }
}
