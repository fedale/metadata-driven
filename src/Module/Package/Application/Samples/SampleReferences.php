<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

use App\Module\Metadata\Contract\Dto\ManyToManyOnDelete;
use App\Module\Metadata\Contract\Dto\OnDelete;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\WholeRecordsInterface;

/**
 * Which records point at which, read as they are needed, for one removal of samples. Every record
 * counts, those the user may not read too.
 *
 * @internal used by SampleRemover
 */
final class SampleReferences
{
    /** @var array<string, list<array{object: string, field: string, effect: Pointer::*}>> by target object */
    private array $fields = [];

    /** @var array<string, list<Pointer>> by the record pointed at */
    private array $pointers = [];

    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly WholeRecordsInterface $records,
    ) {
    }

    /**
     * @return list<Pointer>
     */
    public function to(RecordKey $record): array
    {
        return $this->pointers[(string) $record] ??= $this->read($record);
    }

    /**
     * @return list<Pointer>
     */
    private function read(RecordKey $record): array
    {
        $pointers = [];
        foreach ($this->fieldsTo($record->object) as ['object' => $object, 'field' => $field, 'effect' => $effect]) {
            foreach ($this->records->referencingIds($object, $field, $record->id) as $id) {
                $pointers[] = new Pointer(new RecordKey($object, $id), $effect);
            }
        }

        return $pointers;
    }

    /**
     * @return list<array{object: string, field: string, effect: Pointer::*}>
     */
    private function fieldsTo(string $object): array
    {
        if (isset($this->fields[$object])) {
            return $this->fields[$object];
        }
        $fields = [];
        foreach ($this->metadata->incomingRelations($object) as $reference) {
            $fields[] = ['object' => $reference->object->name, 'field' => $reference->field->name, 'effect' => match ($reference->settings->onDelete) {
                OnDelete::Cascade => Pointer::DELETED,
                OnDelete::SetNull => Pointer::EMPTIED,
                OnDelete::Restrict => Pointer::HOLDS,
            }];
        }
        foreach ($this->metadata->incomingManyToMany($object) as $link) {
            // Through a junction object, its relations say it, above.
            if (!$link->settings->goesThrough()) {
                $fields[] = ['object' => $link->object->name, 'field' => $link->field->name, 'effect' => match ($link->settings->onDelete) {
                    ManyToManyOnDelete::Unlink => Pointer::EMPTIED,
                    ManyToManyOnDelete::Restrict => Pointer::HOLDS,
                }];
            }
        }

        // What is archived may be restored, and is read by no one else.
        foreach ([...$this->metadata->allObjects(), ...$this->metadata->archivedObjects()] as $source) {
            foreach ($source->isActive ? $source->archivedFields : [...$source->fields, ...$source->archivedFields] as $field) {
                $link = $field->manyToMany();
                if ($object === ($field->relation()->target ?? (null === $link || $link->goesThrough() ? null : $link->target))) {
                    $fields[] = ['object' => $source->name, 'field' => $field->name, 'effect' => Pointer::UNSEEN];
                }
            }
        }

        return $this->fields[$object] = $fields;
    }
}
