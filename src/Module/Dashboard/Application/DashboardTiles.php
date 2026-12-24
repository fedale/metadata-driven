<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Model\TileFilter;
use App\Module\Dashboard\Domain\Model\TileType;
use App\Module\Dashboard\Domain\Model\TileValue;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Preference\Contract\FormatsInterface;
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

    public function __construct(
        // The labels in the reader's language.
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private FieldAccessInterface $fields,
        private RecordFinderInterface $finder,
        private RecordTextsInterface $texts,
        private RuleVariablesInterface $variables,
        private FormatsInterface $formats,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws TileUnavailable
     */
    public function show(TileDefinition $tile): TileContent
    {
        if ($this->metadata->hasObject($tile->object) && !$this->access->canRecords($tile->object, RecordAction::Read)) {
            throw new TileUnavailable(new Message('dashboard.no_right', 'the records of "%object%" can\'t be read', ['object' => $tile->object]));
        }
        try {
            return $this->read($tile);
        } catch (InvalidRecordSearch $e) {
            throw new TileUnavailable($e->getMessage(), $e);
        }
    }

    /**
     * The tile's content whether or not the object's records may be read: to check a definition
     * before it is saved, its content thrown away.
     *
     * @throws InvalidRecordSearch what the tile asks makes no sense for its fields
     * @throws TileUnavailable
     */
    public function read(TileDefinition $tile): TileContent
    {
        if (!$this->metadata->hasObject($tile->object)) {
            throw new TileUnavailable(new Message('dashboard.object_gone', 'there is no object "%object%" any more', ['object' => $tile->object]));
        }
        $object = $this->metadata->getObject($tile->object);
        $filters = $this->filters($tile);

        return match ($tile->type) {
            TileType::Number => $this->number($object, $tile, $filters),
            TileType::Table => $this->table($object, $tile, $filters),
            TileType::Records => $this->records($object, $tile, $filters),
        };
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
        $field = $object->fields[$tile->groupBy ?? ''] ?? throw new InvalidRecordSearch(\sprintf('Object "%s" has no field "%s".', $object->name, $tile->groupBy));
        $period = $tile->period ?? (self::isDate($field) ? 'month' : null);
        // Without a sort: the latest periods first, or the largest groups.
        $grouping = new RecordGrouping(
            $field->name,
            $period,
            $this->formats->current()->zone()->getName(),
            $tile->sort ?? (null === $period ? RecordGrouping::BY_COUNT : RecordGrouping::BY_GROUP),
            null === $tile->sort || $tile->descending,
            $tile->limit,
        );
        $found = $this->finder->aggregate($object->name, $filters, self::measures($tile), $grouping);

        $names = $this->texts->ofGroups($object, $grouping, $found->groups);
        $rows = [];
        foreach ($found->groups as $i => $group) {
            $name = match (true) {
                \is_bool($group->value) => $this->translator->trans($group->value ? 'dashboard.yes' : 'dashboard.no'),
                null === $group->value => $this->translator->trans('dashboard.none'),
                default => $names[$i] ?? '',
            };
            $rows[] = ['record' => null, 'cells' => [$name, ...$this->valueTexts($object, $tile, $group)]];
        }

        return new TileContent(
            $object->name,
            $object->labelPlural,
            columns: [
                ['label' => $field->label, 'numeric' => false],
                ...array_map(fn (TileValue $value): array => ['label' => $this->valueLabel($object, $value), 'numeric' => true], $tile->values),
            ],
            rows: $rows,
            totals: $this->valueTexts($object, $tile, $found->total),
            records: $found->total->count,
            more: $found->more,
        );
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
        $rows = [];
        foreach ($found->records as $i => $record) {
            $rows[] = ['record' => $record->id, 'cells' => array_map(static fn (string $name): string => $texts[$i][$name] ?? '', $shown)];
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
     * The filters with the variables' values, as they are now.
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

        return array_map(static fn (TileFilter $filter): RecordFilter => new RecordFilter(
            $filter->field,
            $filter->operator,
            \is_array($filter->value) ? array_map($resolve, $filter->value) : $resolve($filter->value),
        ), $tile->filters);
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

    private function valueLabel(ObjectDefinitionDto $object, TileValue $value): string
    {
        return null === $value->field
            ? $this->translator->trans('dashboard.value.count')
            : $this->translator->trans('dashboard.value.'.$value->function, ['%field%' => $object->field($value->field)->label]);
    }

    /** A formula may give a date too. */
    private static function isDate(FieldDefinitionDto $field): bool
    {
        return 'date' === $field->type || ($field->isFormula() && 'date' === ($field->settings['returns'] ?? null));
    }
}
