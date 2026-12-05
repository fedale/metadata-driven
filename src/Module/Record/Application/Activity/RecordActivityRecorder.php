<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\File\Contract\FileStorageInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\RecordEventScopeInterface;
use App\Module\Record\Domain\Activity\RecordActivity;
use App\Module\Record\Domain\Activity\RecordActivityPath;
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
 * - formulas and rollups: never (computed, they follow their sources).
 */
final class RecordActivityRecorder
{
    public function __construct(
        private readonly RecordActivityLog $log,
        private readonly RecordEventScopeInterface $scope,
        private readonly Security $security,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly FileStorageInterface $files,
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
        if ([] !== $changes) {
            $this->add($object, RecordWriteAction::Update, $after->id, $changes);
        }
    }

    public function deleted(ObjectDefinitionDto $object, string $id): void
    {
        $this->add($object, RecordWriteAction::Delete, $id, []);
    }

    /**
     * @param list<array<string, mixed>> $changes
     */
    private function add(ObjectDefinitionDto $object, RecordWriteAction $action, string $id, array $changes): void
    {
        $actor = $this->security->getUser()?->getUserIdentifier();
        [$path, $ref] = $this->path($actor);
        $this->log->add(new RecordActivity(
            Uuid::v7()->toRfc4122(),
            $object->id,
            $object->name,
            $id,
            $action,
            new \DateTimeImmutable(),
            $actor,
            $path,
            $ref,
            null,
            $changes,
        ));
    }

    /**
     * Coarse until phase 1 of the plan names the import, the commands and the packages: the
     * run of a workflow, a package's write, someone signed in, or no one.
     *
     * @return array{RecordActivityPath, ?string}
     */
    private function path(?string $actor): array
    {
        $origin = $this->scope->origin();

        return match (true) {
            null !== $origin => [RecordActivityPath::Workflow, $origin->runId],
            $this->scope->isPackageWrite() => [RecordActivityPath::Package, null],
            null !== $actor => [RecordActivityPath::Form, null],
            default => [RecordActivityPath::System, null],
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
