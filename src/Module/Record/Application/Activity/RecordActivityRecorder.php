<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\File\Contract\FileStorageInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Application\State\TransitionContext;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordActivitySource;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\RecordEventScopeInterface;
use App\Module\Record\Domain\Activity\RecordActivity;
use App\Module\Record\Domain\Repository\RecordActivityLog;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Uid\Uuid;

/**
 * Adds a record's write to its activity (docs/internal/audit-timeline-plan.md), called by
 * RecordManager in the transaction of the write, whatever the event scope says: a workflow's
 * quiet write and a package's seeds are lines too. A line holds every field the write changed,
 * as stored, whoever may read it: the reader's rights filter it when shown.
 *
 * - a password: "changed", never a value;
 * - a file field: its files' ids and names, as they were then;
 * - a many-to-many field: the linked ids added and removed;
 * - formulas and rollups: never (computed, they follow their sources);
 * - a transition taken: its name, on the status field's entry.
 *
 * The path is the innermost source of RecordActivityScope (a workflow's run, an import, a
 * package, a command, a cascade); without one, the event scope's run or package, then whoever
 * is signed in (a page of the application), then no one.
 */
final class RecordActivityRecorder
{
    public function __construct(
        private readonly RecordActivityLog $log,
        private readonly RecordEventScopeInterface $scope,
        private readonly Security $security,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly FileStorageInterface $files,
        private readonly RecordActivityScope $sources,
        private readonly TransitionContext $transitions,
    ) {
    }

    /**
     * @param array<string, mixed> $written the values written, as validated, keyed by field name
     */
    public function created(ObjectDefinitionDto $object, RecordOutput $record, array $written): void
    {
        $this->add($object, RecordWriteAction::Create, $record->id, $this->changes($object, null, $record, $written));
    }

    /**
     * Nothing when the write changed no value (the same values written again).
     *
     * @param array<string, mixed> $written the values written, as validated, keyed by field name
     */
    public function updated(ObjectDefinitionDto $object, RecordOutput $before, RecordOutput $after, array $written): void
    {
        $changes = $this->changes($object, $before, $after, $written);
        $transition = $this->transitions->of($object->name, $after->id);
        if (null !== $transition) {
            foreach ($changes as $i => $change) {
                if ($transition->field === $change['name']) {
                    $changes[$i]['transition'] = $transition->name;
                }
            }
        }
        if ([] !== $changes) {
            $this->add($object, RecordWriteAction::Update, $after->id, $changes);
        }
    }

    public function deleted(ObjectDefinitionDto $object, string $id): void
    {
        $this->add($object, RecordWriteAction::Delete, $id, []);
    }

    /**
     * A deleted record brought back, with the relations emptied then: they point at a record
     * deleted since.
     *
     * @param array<string, string> $emptied the id of the record deleted, by field name
     */
    public function restored(ObjectDefinitionDto $object, string $id, array $emptied): void
    {
        $changes = [];
        foreach ($emptied as $name => $deletedId) {
            $changes[] = ['field' => $object->field($name)->id, 'name' => $name, 'old' => $deletedId, 'new' => null];
        }
        $this->add($object, RecordWriteAction::Restore, $id, $changes);
    }

    /**
     * The records whose relation a delete emptied (set_null), or whose many-to-many field lost
     * its link to the record deleted: an update of each, from $deletedId to nothing.
     *
     * @param list<string> $ids
     */
    public function cleared(ObjectDefinitionDto $object, FieldDefinitionDto $field, array $ids, string $deletedId): void
    {
        $change = ['field' => $field->id, 'name' => $field->name]
            + (null !== $field->manyToMany() ? ['added' => [], 'removed' => [$deletedId]] : ['old' => $deletedId, 'new' => null]);
        foreach ($ids as $id) {
            $this->add($object, RecordWriteAction::Update, $id, [$change]);
        }
    }

    /**
     * @param list<array<string, mixed>> $changes
     */
    private function add(ObjectDefinitionDto $object, RecordWriteAction $action, string $id, array $changes): void
    {
        $source = $this->source();
        // An API key is no one: the path names it.
        $actor = $source->actor ?? (RecordActivityPath::Api === $source->path ? null : $this->security->getUser()?->getUserIdentifier());
        $this->log->add(new RecordActivity(
            Uuid::v7()->toRfc4122(),
            $object->id,
            $object->name,
            $id,
            $action,
            new \DateTimeImmutable(),
            $actor,
            $source->path,
            $source->ref,
            $source->label,
            $changes,
        ));
    }

    private function source(): RecordActivitySource
    {
        $source = $this->sources->current();
        $origin = $this->scope->origin();

        return match (true) {
            null !== $source => $source,
            null !== $origin => new RecordActivitySource(RecordActivityPath::Workflow, $origin->runId),
            $this->scope->isPackageWrite() => new RecordActivitySource(RecordActivityPath::Package),
            null !== $this->security->getUser() => new RecordActivitySource(RecordActivityPath::Form),
            default => new RecordActivitySource(RecordActivityPath::System),
        };
    }

    /**
     * @param array<string, mixed> $written
     *
     * @return list<array<string, mixed>>
     */
    private function changes(ObjectDefinitionDto $object, ?RecordOutput $before, RecordOutput $after, array $written): array
    {
        $changes = [];
        foreach ($object->fields as $name => $field) {
            if ($field->isComputed()) {
                continue;
            }
            $entry = ['field' => $field->id, 'name' => $name];
            if ($this->fieldTypes->get($field->type)->isWriteOnly()) {
                // Never read back: written means changed, on create when given a value.
                if (\array_key_exists($name, $written) && (null !== $before || null !== $written[$name])) {
                    $changes[] = $entry + ['changed' => true];
                }
                continue;
            }
            $old = $before?->get($name);
            $new = $after->get($name);
            if (null !== $field->manyToMany()) {
                $oldIds = self::ids($old);
                $newIds = self::ids($new);
                $added = array_values(array_diff($newIds, $oldIds));
                $removed = array_values(array_diff($oldIds, $newIds));
                if ([] !== $added || [] !== $removed) {
                    $changes[] = $entry + ['added' => $added, 'removed' => $removed];
                }
                continue;
            }
            // Loose: a decimal read back as "10.50" is the "10.5" written, a date the same day.
            if (null === $before ? null === $new : $old == $new) {
                continue;
            }
            $change = null === $before ? [] : ['old' => $this->value($field, $old)];
            $changes[] = $entry + $change + ['new' => $this->value($field, $new)];
        }

        return $changes;
    }

    /**
     * A value as JSON keeps it: a date as text, a file as its id and name.
     */
    private function value(FieldDefinitionDto $field, mixed $value): mixed
    {
        if ('file' === $field->type) {
            return $this->files($value);
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(match (true) {
                'time' === $field->type => 'H:i:s',
                true === ($field->settings['includeTime'] ?? false) => 'Y-m-d\TH:i:s',
                default => 'Y-m-d',
            });
        }

        return $value;
    }

    /**
     * One file or a list of them, as {id, name}; a file gone since, by its id alone.
     *
     * @return array{id: string, name: ?string}|list<array{id: string, name: ?string}>|null
     */
    private function files(mixed $value): ?array
    {
        if (null === $value) {
            return null;
        }
        $ids = self::ids($value);
        $stored = $this->files->findMany($ids);
        $files = array_map(static fn (string $id): array => ['id' => $id, 'name' => ($stored[$id] ?? null)?->originalName], $ids);

        return \is_array($value) ? $files : ($files[0] ?? null);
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
