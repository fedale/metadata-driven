<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\OnDelete;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Activity\RecordActivityRecorder;
use App\Module\Record\Application\Activity\RecordActors;
use App\Module\Record\Application\Activity\RecordHistory;
use App\Module\Record\Contract\DeletedRecordsInterface;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordRestored;
use App\Module\Record\Contract\Exception\RecordNotFound;
use App\Module\Record\Contract\Exception\RecordRestoreRefused;
use App\Module\Record\Domain\Activity\RecordActivity;
use App\Module\Record\Domain\Exception\UniqueValueConflict;
use App\Module\Record\Domain\Repository\DeletedRecord;
use App\Module\Record\Domain\Repository\RecordActivityLog;
use App\Module\Record\Domain\Repository\RecordStore;
use App\Module\Validation\Contract\ReferenceCheckerInterface;
use App\Shared\Transaction\TransactionRunner;
use Symfony\Component\DependencyInjection\Attribute\Target;

final readonly class DeletedRecords implements DeletedRecordsInterface
{
    public function __construct(
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private RecordStore $store,
        private ReferenceCheckerInterface $references,
        private TransactionRunner $transactions,
        private FieldAccess $fields,
        private RecordWritePolicies $policies,
        private RecordLabels $labels,
        private RecordActivityRecorder $activity,
        private RecordActivityLog $log,
        private RecordHistory $history,
        private RecordActors $actors,
    ) {
    }

    /**
     * Whether the object has deleted records the user may read.
     */
    public function any(ObjectDefinitionDto $object): bool
    {
        return [] !== $this->store->deleted($object, 1, 0, $this->fields->scope($object, RecordAction::Read));
    }

    /**
     * The deleted records the user may read, the last deleted first, with who deleted them as
     * the history tells it.
     *
     * @return list<DeletedRecordLine>
     */
    public function page(ObjectDefinitionDto $object, int $limit, int $offset = 0): array
    {
        $deleted = $this->store->deleted($object, $limit, $offset, $this->fields->scope($object, RecordAction::Read));
        $deletions = $this->log->deletions($object->id, array_map(static fn (DeletedRecord $line): string => $line->record->id, $deleted));

        return array_map(function (DeletedRecord $line) use ($object, $deletions): DeletedRecordLine {
            $deletion = $deletions[$line->record->id] ?? null;

            return new DeletedRecordLine(
                $line->record->id,
                $this->label($object, $line),
                $line->deletedAt,
                $deletion,
                null === $deletion ? null : $this->actors->label($deletion->actor),
                null === $deletion ? null : $this->pathLabel($object, $line, $deletion),
                $this->policies->permits($object, RecordAction::Delete, $line->record),
            );
        }, $deleted);
    }

    public function restore(string $objectName, string $id): RecordRestored
    {
        $object = $this->metadata->getObject($objectName);
        $id = $object->keyType->normalize($id) ?? throw RecordNotFound::withId($object->name, $id);

        return $this->transactions->run(function () use ($object, $id): RecordRestored {
            $deleted = $this->store->findDeleted($object, $id, $this->fields->scope($object, RecordAction::Read)) ?? throw RecordNotFound::withId($object->name, $id);
            if (!$this->policies->permits($object, RecordAction::Delete, $deleted->record)) {
                throw RecordRestoreRefused::byPolicy();
            }
            $found = $this->withCascade($object, $deleted);
            $kept = $this->restorable($found);
            $root = self::key($object, $id);
            if (!isset($kept[$root])) {
                throw $this->refusal($object, $deleted, $found);
            }
            $now = new \DateTimeImmutable();
            try {
                foreach ($kept as [$of, $line]) {
                    $this->bringBack($of, $line, $kept, $now);
                }
            } catch (UniqueValueConflict) {
                throw RecordRestoreRefused::valuesTaken();
            }

            return new RecordRestored(\count($kept) - 1, \count($found) - \count($kept));
        });
    }

    public function releaseUniqueValues(string $objectName, string $id): void
    {
        $object = $this->metadata->getObject($objectName);
        $id = $object->keyType->normalize($id);
        if (null !== $id) {
            $this->store->releaseUniqueValues($object, $id);
        }
    }

    /**
     * The record and those its deletion cascaded to, in turn.
     *
     * @return array<string, array{ObjectDefinitionDto, DeletedRecord}> by key()
     */
    private function withCascade(ObjectDefinitionDto $object, DeletedRecord $deleted): array
    {
        $found = [self::key($object, $deleted->record->id) => [$object, $deleted]];
        $pending = [[$object, $deleted]];
        while (null !== $next = array_shift($pending)) {
            [$of, $line] = $next;
            foreach ($this->metadata->incomingRelations($of->name) as $reference) {
                if (OnDelete::Cascade !== $reference->settings->onDelete) {
                    continue;
                }
                foreach ($this->store->deletedWith($reference->object, $reference->field, $line->record->id, $deleted->deletedAt) as $child) {
                    $key = self::key($reference->object, $child->record->id);
                    if (!isset($found[$key])) {
                        $found[$key] = $pending[] = [$reference->object, $child];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Those that can come back: every record they need is live, or comes back with them. One left
     * out may be what another needs, so the rest is looked at again until none is.
     *
     * @param array<string, array{ObjectDefinitionDto, DeletedRecord}> $found
     *
     * @return array<string, array{ObjectDefinitionDto, DeletedRecord}>
     */
    private function restorable(array $found): array
    {
        do {
            $before = \count($found);
            foreach ($found as $key => [$object, $line]) {
                foreach ($this->goneTargets($object, $line, $found) as [$rule]) {
                    if (OnDelete::SetNull !== $rule) {
                        unset($found[$key]);
                        break;
                    }
                }
            }
        } while (\count($found) < $before);

        return $found;
    }

    /**
     * The relations of the record pointing at one that is deleted and doesn't come back with it.
     *
     * @param array<string, array{ObjectDefinitionDto, DeletedRecord}> $found
     *
     * @return array<string, array{OnDelete, string}> the delete rule and the id it holds, by field name
     */
    private function goneTargets(ObjectDefinitionDto $object, DeletedRecord $line, array $found): array
    {
        $gone = [];
        foreach ($object->fields as $name => $field) {
            $relation = $field->relation();
            $targetId = $line->record->get($name);
            if (null === $relation || !\is_string($targetId) || !$this->metadata->hasObject($relation->target)) {
                continue;
            }
            $target = $this->metadata->getObject($relation->target);
            if (!isset($found[self::key($target, $targetId)]) && !$this->references->exists($target, $targetId)) {
                $gone[$name] = [$relation->onDelete, $targetId];
            }
        }

        return $gone;
    }

    /**
     * @param array<string, array{ObjectDefinitionDto, DeletedRecord}> $kept
     *
     * @throws UniqueValueConflict
     */
    private function bringBack(ObjectDefinitionDto $object, DeletedRecord $line, array $kept, \DateTimeImmutable $now): void
    {
        $id = $line->record->id;
        if (!$this->store->undelete($object, $id, $now)) {
            throw RecordNotFound::withId($object->name, $id);
        }
        $emptied = array_map(static fn (array $gone): string => $gone[1], $this->goneTargets($object, $line, $kept));
        if ([] !== $emptied) {
            $this->store->update($object, $id, array_fill_keys(array_keys($emptied), null), $now);
        }
        $this->activity->restored($object, $id, $emptied);
    }

    /**
     * @param array<string, array{ObjectDefinitionDto, DeletedRecord}> $found
     */
    private function refusal(ObjectDefinitionDto $object, DeletedRecord $deleted, array $found): RecordRestoreRefused
    {
        $hidden = false;
        foreach ($this->goneTargets($object, $deleted, $found) as $name => [$rule, $targetId]) {
            if (OnDelete::SetNull === $rule) {
                continue;
            }
            $field = $object->field($name);
            if (!$this->fields->canRead($object, $field)) {
                $hidden = true;
                continue;
            }
            $target = $this->metadata->getObject((string) $field->relation()?->target);
            // Named to whoever may read it only.
            $gone = $this->store->findDeleted($target, $targetId, $this->fields->scope($target, RecordAction::Read));

            return RecordRestoreRefused::pointsAtDeleted($field->label, null === $gone ? null : $this->label($target, $gone));
        }

        if ($hidden) {
            return RecordRestoreRefused::pointsAtHidden();
        }

        throw new \LogicException(\sprintf('Nothing keeps the record "%s" of "%s" from coming back.', $deleted->record->id, $object->name));
    }

    /**
     * What the deletion went through, as RecordHistory::pathLabel() tells it; a cascade's record
     * only to whoever may read that very record, and the relation that led to it.
     */
    private function pathLabel(ObjectDefinitionDto $object, DeletedRecord $line, RecordActivity $deletion): ?string
    {
        $label = $this->history->pathLabel($deletion);
        if (null === $label || RecordActivityPath::Cascade !== $deletion->path) {
            return $label;
        }
        [$name, $id] = explode(':', (string) $deletion->pathRef, 2) + [1 => ''];
        if (!$this->metadata->hasObject($name)) {
            return null;
        }
        $through = array_filter($object->fields, static fn (FieldDefinitionDto $field): bool => $name === $field->relation()?->target && $id === $line->record->get($field->name));
        if ([] !== $through && !array_any($through, fn (FieldDefinitionDto $field): bool => $this->fields->canRead($object, $field))) {
            return null;
        }
        $parent = $this->metadata->getObject($name);
        $scope = $this->fields->scope($parent, RecordAction::Read);
        $record = $this->store->findDeleted($parent, $id, $scope)->record ?? $this->store->find($parent, $id, $scope);

        return null === $record ? null : $this->labels->of($parent, $this->fields->readable($parent, $record)) ?? RecordLabels::fallback($id);
    }

    private function label(ObjectDefinitionDto $object, DeletedRecord $line): string
    {
        return $this->labels->of($object, $this->fields->readable($object, $line->record)) ?? RecordLabels::fallback($line->record->id);
    }

    private static function key(ObjectDefinitionDto $object, string $id): string
    {
        return $object->name.':'.$id;
    }
}
