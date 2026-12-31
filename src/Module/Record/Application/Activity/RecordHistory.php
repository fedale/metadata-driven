<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\OnDelete;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\RecordLookupInterface;
use App\Module\Record\Domain\Activity\RecordActivity;
use App\Module\Record\Domain\Repository\RecordActivityLog;
use App\Module\Record\Domain\Repository\RecordStore;

/**
 * A record's history as its reader may see it (docs/internal/audit-timeline-plan.md, decision
 * 4): the fields they may not read today left out of each change, whatever they were then, and
 * an update that touched only those left out whole, so that even its time tells nothing. The
 * related records by their labels, behind their object's read right; a field gone since (purged)
 * is left out too.
 *
 * The caller checks that the reader may read the record.
 */
final class RecordHistory
{
    public function __construct(
        private readonly RecordActivityLog $log,
        private readonly FieldAccess $fields,
        private readonly AccessCheckerInterface $access,
        private readonly RecordLookupInterface $lookup,
        private readonly RecordActors $actors,
        private readonly MetadataRegistryInterface $metadata,
        private readonly RecordStore $store,
        private readonly RecordLabels $labels,
    ) {
    }

    /**
     * Up to $limit entries, newest first, from the $offset-th line of the record's activity on.
     *
     * @param ObjectDefinitionDto $object its labels in the reader's language
     */
    public function page(ObjectDefinitionDto $object, string $id, int $offset = 0, int $limit = 20): HistoryPage
    {
        $byId = [];
        foreach ($object->fields as $field) {
            $byId[$field->id] = $field;
        }

        /** @var list<array{RecordActivity, list<array{FieldDefinitionDto, array<string, mixed>}>}> $kept */
        $kept = [];
        $offset = max(0, $offset);
        $next = null;
        // Lines left out make a page shorter: read on until it is full or the activity ends. A
        // line read once the page is full starts the next one.
        do {
            $lines = $this->log->ofRecord($object->id, $id, $limit, $offset);
            foreach ($lines as $line) {
                if (\count($kept) === $limit) {
                    $next = $offset;
                    break 2;
                }
                ++$offset;
                $changes = [];
                foreach ($line->changes as $change) {
                    $field = $byId[\is_string($change['field'] ?? null) ? $change['field'] : ''] ?? null;
                    if (null !== $field && $this->fields->canRead($object, $field)) {
                        $changes[] = [$field, $change];
                    }
                }
                if (RecordWriteAction::Update !== $line->action || [] !== $changes) {
                    $kept[] = [$line, $changes];
                }
            }
        } while (\count($lines) === $limit);

        $labels = $this->labels($kept);

        return new HistoryPage(array_map(
            fn (array $entry): HistoryEntry => new HistoryEntry($entry[0], array_map(
                fn (array $change): HistoryChange => $this->change($change[0], $change[1], $labels),
                $entry[1],
            ), $this->pathLabel($object, $entry[0]), $this->actors->label($entry[0]->actor)),
            $kept,
        ), $next);
    }

    /**
     * The path's label, unless it names a record the reader may not read: a cascade's names the
     * record deleted ("because Acme was deleted"), shown to whoever may read that very record only,
     * and never when what led to it may be a relation they may not read (hidesCascadeOf()).
     *
     * DbalActivityGridSource says the same in SQL.
     */
    public function pathLabel(ObjectDefinitionDto $object, RecordActivity $line): ?string
    {
        if (RecordActivityPath::Cascade !== $line->path || null === $line->pathLabel) {
            return $line->pathLabel;
        }
        [$name, $id] = explode(':', (string) $line->pathRef, 2) + [1 => ''];
        if (!$this->metadata->hasObject($name) || !$this->access->canRecords($name, RecordAction::Read)) {
            return null;
        }
        $deleted = $this->metadata->getObject($name);
        if (!$this->namesRecordsOf($deleted) || (RecordWriteAction::Delete === $line->action && $this->hidesCascadeOf($object, $deleted))) {
            return null;
        }

        return $this->reads($deleted, $id) ? $line->pathLabel : null;
    }

    /**
     * Whether the reader may read the field that names the object's records: the fields of their role's
     * policy may leave it out.
     */
    public function namesRecordsOf(ObjectDefinitionDto $object): bool
    {
        $field = $this->labels->fieldFor($object);

        return null !== $field && $this->fields->canRead($object, $field);
    }

    /**
     * Whether the records of $object may go with one of $deleted through a relation the reader may not
     * read: a line tells what was deleted, not which relation led to it.
     */
    public function hidesCascadeOf(ObjectDefinitionDto $object, ObjectDefinitionDto $deleted): bool
    {
        foreach ($object->fields as $field) {
            $relation = $field->relation();
            if (OnDelete::Cascade === $relation?->onDelete && $deleted->name === $relation->target && !$this->fields->canRead($object, $field)) {
                return true;
            }
        }

        return false;
    }

    /** Live or deleted, by its last values. */
    private function reads(ObjectDefinitionDto $object, string $id): bool
    {
        $scope = $this->fields->scope($object, RecordAction::Read);
        if ($scope->isUnrestricted()) {
            return true;
        }
        $id = $object->keyType->normalize($id);

        return $scope->reachesRows && null !== $id
            && null !== ($this->store->findDeleted($object, $id, $scope) ?? $this->store->find($object, $id, $scope));
    }

    /**
     * @param array<string, mixed>                       $change
     * @param array<string, array<string, string|false>> $labels by object, id => label; false: not to be shown
     */
    private function change(FieldDefinitionDto $field, array $change, array $labels): HistoryChange
    {
        $transition = \is_string($change['transition'] ?? null) ? $change['transition'] : null;
        // By its label, as the record's buttons name it; by its name, once gone.
        foreach (null === $transition ? [] : (\is_array($field->settings['transitions'] ?? null) ? $field->settings['transitions'] : []) as $taken) {
            if (\is_array($taken) && $transition === ($taken['name'] ?? null) && \is_string($taken['label'] ?? null)) {
                $transition = $taken['label'];
            }
        }
        if (true === ($change['changed'] ?? null)) {
            return new HistoryChange($field->label, HistoryChange::SECRET, field: $field->name);
        }
        $target = $field->target();
        if (null !== $field->manyToMany()) {
            return new HistoryChange(
                $field->label,
                HistoryChange::LINKS,
                added: array_map(fn (string $id): HistoryValue => $this->related((string) $target, $id, $labels), self::ids($change['added'] ?? [])),
                removed: array_map(fn (string $id): HistoryValue => $this->related((string) $target, $id, $labels), self::ids($change['removed'] ?? [])),
                field: $field->name,
            );
        }
        $value = fn (mixed $value): HistoryValue => null === $target ? $this->value($field, $value) : (null === $value ? HistoryValue::empty() : $this->related($target, (string) (\is_scalar($value) ? $value : ''), $labels));

        return new HistoryChange(
            $field->label,
            \array_key_exists('old', $change) ? HistoryChange::CHANGE : HistoryChange::SET,
            $value($change['old'] ?? null),
            $value($change['new'] ?? null),
            transition: $transition,
            field: $field->name,
        );
    }

    /**
     * The labels of the related records the page names, for the objects the reader may read.
     *
     * @param list<array{RecordActivity, list<array{FieldDefinitionDto, array<string, mixed>}>}> $entries
     *
     * @return array<string, array<string, string|false>>
     */
    private function labels(array $entries): array
    {
        $ids = [];
        foreach ($entries as [, $changes]) {
            foreach ($changes as [$field, $change]) {
                $target = $field->target();
                if (null === $target) {
                    continue;
                }
                foreach ([...self::ids($change['added'] ?? []), ...self::ids($change['removed'] ?? []), ...self::ids($change['old'] ?? null), ...self::ids($change['new'] ?? null)] as $id) {
                    $ids[$target][$id] = true;
                }
            }
        }
        $labels = [];
        foreach ($ids as $target => $targetIds) {
            $labels[$target] = $this->access->canRecords($target, RecordAction::Read)
                ? $this->lookup->labels($target, array_map(strval(...), array_keys($targetIds)))
                : array_fill_keys(array_map(strval(...), array_keys($targetIds)), false);
        }

        return $labels;
    }

    /**
     * @param array<string, array<string, string|false>> $labels
     */
    private function related(string $target, string $id, array $labels): HistoryValue
    {
        $label = $labels[$target][$id] ?? null;

        return match (true) {
            false === $label => HistoryValue::hidden(),
            null === $label => HistoryValue::gone(),
            default => HistoryValue::text($label),
        };
    }

    private function value(FieldDefinitionDto $field, mixed $value): HistoryValue
    {
        if (null === $value || '' === $value || [] === $value) {
            return HistoryValue::empty();
        }
        $options = match ($field->type) {
            'select' => $field->settings['options'] ?? [],
            'status' => $field->settings['states'] ?? [],
            default => null,
        };
        if (\is_array($options) && \is_scalar($value)) {
            foreach ($options as $option) {
                if (\is_array($option) && \is_scalar($option['value'] ?? null) && (string) $option['value'] === (string) $value && \is_string($option['label'] ?? null)) {
                    return HistoryValue::text($option['label']);
                }
            }

            return HistoryValue::text((string) $value);
        }

        return match (true) {
            'file' === $field->type => HistoryValue::text(implode(', ', array_map(
                // By its name; by its id, a file whose name was not found then.
                static fn (mixed $file): string => \is_array($file) ? (\is_string($file['name'] ?? null) ? $file['name'] : (\is_string($file['id'] ?? null) ? $file['id'] : '')) : '',
                \is_array($value) && array_is_list($value) ? $value : [$value],
            ))),
            \is_bool($value) => HistoryValue::boolean($value),
            'number' === $field->type && is_numeric($value) => HistoryValue::number($value, \is_int($field->settings['decimals'] ?? null) ? $field->settings['decimals'] : 0),
            'time' === $field->type && \is_string($value) => HistoryValue::date($value, HistoryValue::TIME),
            'date' === $field->type && \is_string($value) => HistoryValue::date($value, true === ($field->settings['includeTime'] ?? false) ? HistoryValue::DATETIME : HistoryValue::DATE),
            \is_array($value) => HistoryValue::text(implode(', ', array_map(static fn (mixed $item): string => \is_scalar($item) ? (string) $item : '', $value))),
            \is_scalar($value) => HistoryValue::text((string) $value),
            default => HistoryValue::empty(),
        };
    }

    /**
     * @return list<string>
     */
    private static function ids(mixed $value): array
    {
        $ids = [];
        foreach (\is_array($value) ? $value : [$value] as $id) {
            if (\is_string($id) || \is_int($id)) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }
}
