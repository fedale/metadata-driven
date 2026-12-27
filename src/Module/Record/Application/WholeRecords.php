<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\WholeRecordsInterface;
use App\Module\Record\Domain\Repository\RecordStore;

final readonly class WholeRecords implements WholeRecordsInterface
{
    public function __construct(
        private MetadataRegistryInterface $metadata,
        private RecordStore $store,
    ) {
    }

    public function find(string $objectName, string $id): ?RecordOutput
    {
        $object = $this->metadata->getObject($objectName);
        $id = $object->keyType->normalize($id);

        return null === $id ? null : $this->store->find($object, $id);
    }

    public function referencingIds(string $objectName, string $fieldName, string $targetId): array
    {
        $object = $this->metadata->archivedObjects()[$objectName] ?? $this->metadata->getObject($objectName);
        $field = $object->archivedFields[$fieldName] ?? $object->field($fieldName);

        return $this->store->referencingIds($object, $field, $targetId);
    }
}
