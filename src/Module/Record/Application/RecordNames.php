<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\Record\Contract\RecordLookupInterface;

/**
 * The names of the records others point at, for whoever may read them: the object, its label
 * field and the record. One left out has no name, whatever the reason.
 */
final readonly class RecordNames
{
    public function __construct(
        private RecordLookupInterface $lookup,
        private RecordLabels $labels,
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private FieldAccessInterface $fields,
    ) {
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string> id => name
     */
    public function of(string $objectName, array $ids): array
    {
        if ([] === $ids || !$this->metadata->hasObject($objectName) || !$this->access->canRecords($objectName, RecordAction::Read)) {
            return [];
        }
        $object = $this->metadata->getObject($objectName);
        $label = $this->labels->fieldFor($object);
        if (null === $label || !$this->fields->canRead($object, $label)) {
            return [];
        }

        // Only the records in their read scope; a short form of its id is no name.
        return array_filter(
            $this->lookup->labels($objectName, $ids),
            static fn (string $name, string|int $id): bool => RecordLabels::fallback((string) $id) !== $name,
            \ARRAY_FILTER_USE_BOTH,
        );
    }
}
