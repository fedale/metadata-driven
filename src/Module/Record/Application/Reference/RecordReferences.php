<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Reference;

use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\Contract\ReferenceProviderInterface;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Contract\Dto\RecordLabel;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\Record\Contract\RecordLookupInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The records a message names, for whoever has them in their read scope: a query for each object
 * named. A record is looked for within its object.
 */
final readonly class RecordReferences implements ReferenceProviderInterface
{
    public function __construct(
        private ReadableObjects $objects,
        private RecordLookupInterface $lookup,
        private RecordLabels $labels,
        private FieldAccessInterface $fields,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kind(): ReferenceKind
    {
        return ReferenceKind::Record;
    }

    public function search(string $term, int $limit, ?string $within = null): array
    {
        $object = $this->objects->all()[$within ?? ''] ?? null;
        // Looking for a name one may not read would tell it, a letter at a time.
        if (null === $object || !$this->showsNames($object)) {
            return [];
        }

        return array_map(fn (RecordLabel $record): Reference => $this->reference($object, $record->id, $record->label), $this->lookup->search($object->name, $term, $limit));
    }

    public function named(array $ids): array
    {
        $byObject = [];
        foreach ($ids as $id) {
            [$objectId, $recordId] = [...explode(':', $id, 2), ''];
            $byObject[$objectId][] = $recordId;
        }
        $named = [];
        foreach (array_intersect_key($this->objects->all(), $byObject) as $objectId => $object) {
            $shown = $this->showsNames($object);
            foreach ($this->lookup->labels($object->name, $byObject[$objectId]) as $recordId => $label) {
                // An integer key is an int as the key of an array.
                $reference = $this->reference($object, (string) $recordId, $shown ? $label : RecordLabels::fallback((string) $recordId));
                $named[$reference->id] = $reference;
            }
        }

        return $named;
    }

    private function showsNames(ObjectDefinitionDto $object): bool
    {
        $label = $this->labels->fieldFor($object);

        return null === $label || $this->fields->canRead($object, $label);
    }

    private function reference(ObjectDefinitionDto $object, string $id, string $label): Reference
    {
        return new Reference(ReferenceKind::Record, $object->id.':'.$id, $label, $object->labelSingular, $this->urls->generate('record_edit', ['object' => $object->name, 'id' => $id]));
    }
}
