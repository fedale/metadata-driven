<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\DeletedRecordsInterface;
use App\Module\Record\Domain\Repository\RecordStore;

final readonly class DeletedRecords implements DeletedRecordsInterface
{
    public function __construct(
        private MetadataRegistryInterface $metadata,
        private RecordStore $store,
    ) {
    }

    public function releaseUniqueValues(string $objectName, string $id): void
    {
        $object = $this->metadata->getObject($objectName);
        $id = $object->keyType->normalize($id);
        if (null !== $id) {
            $this->store->releaseUniqueValues($object, $id);
        }
    }
}
