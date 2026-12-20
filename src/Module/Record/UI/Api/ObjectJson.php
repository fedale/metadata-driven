<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\FieldAccess;

/**
 * The workspace's model as its reader may see it, for the REST API and the MCP server: the
 * objects whose records it may read, and of each the fields it may read (a password, never read,
 * is listed as write-only).
 */
final readonly class ObjectJson
{
    public function __construct(
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private FieldAccess $fields,
        private FieldTypeRegistryInterface $fieldTypes,
    ) {
    }

    /**
     * @return list<ObjectDefinitionDto> the objects whose records the reader may read
     */
    public function readable(): array
    {
        return array_values(array_filter($this->metadata->allObjects(), fn (ObjectDefinitionDto $object): bool => $this->access->canRecords($object->name, RecordAction::Read)));
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(ObjectDefinitionDto $object): array
    {
        return [
            'name' => $object->name,
            'label' => $object->labelSingular,
            'labelPlural' => $object->labelPlural,
            'keyType' => $object->keyType->value,
        ];
    }

    /**
     * The object and the fields its reader may read.
     *
     * @param bool $writes whether the reader may write at all (a read-only token may not)
     *
     * @return array<string, mixed>
     */
    public function describe(ObjectDefinitionDto $object, bool $writes): array
    {
        $fields = [];
        // Writing a field: writing records, and the field's own restriction.
        $writes = $writes && ($this->access->canRecords($object->name, RecordAction::Create) || $this->access->canRecords($object->name, RecordAction::Update));
        foreach ($object->fields as $field) {
            $writeOnly = $this->fieldTypes->get($field->type)->isWriteOnly();
            if ($writeOnly || $this->fields->canRead($object, $field)) {
                $fields[] = $this->field($object, $field, $writeOnly, $writes);
            }
        }

        return self::summary($object) + ['fields' => $fields];
    }

    /**
     * @return array<string, mixed>
     */
    private function field(ObjectDefinitionDto $object, FieldDefinitionDto $field, bool $writeOnly, bool $writes): array
    {
        return [
            'name' => $field->name,
            'label' => $field->label,
            'type' => $field->type,
            'required' => $field->isRequired,
            'unique' => $field->isUnique,
            'computed' => $field->isComputed(),
            'writeOnly' => $writeOnly,
            'writable' => $writes && !$field->isComputed() && $this->fields->canWrite($object, $field),
            'target' => $field->target(),
            'settings' => $field->settings,
        ];
    }
}
