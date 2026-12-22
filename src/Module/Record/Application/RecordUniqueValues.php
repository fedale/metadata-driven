<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\RecordUniqueValuesInterface;
use App\Module\Record\Domain\Repository\RecordStore;

/**
 * Looks a unique value up in the object's table with no read scope: see the interface for who
 * may ask.
 */
final class RecordUniqueValues implements RecordUniqueValuesInterface
{
    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly RecordStore $store,
    ) {
    }

    public function idOf(string $objectName, string $fieldName, string $value): ?string
    {
        $object = $this->metadata->getObject($objectName);
        $field = $object->fields[$fieldName] ?? throw new \InvalidArgumentException(\sprintf('Object "%s" has no field "%s".', $objectName, $fieldName));
        if (!$field->isUnique || '' === $value) {
            return null;
        }

        return $this->store->idsByValues($object, $field, [$value])[$value] ?? null;
    }
}
