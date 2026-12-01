<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application;

use App\Module\Metadata\Contract\Exception\InvalidFieldSettings;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Domain\Exception\InvalidMetadataDefinition;
use App\Module\Metadata\Domain\Model\ObjectDefinition;

/**
 * The checks of a computed field (a formula) against its object, when it is created or its
 * settings change: never required (nobody types it), and its formula fitting the object's other
 * active fields (docs/field-types.md, "formula").
 */
final class ComputedFields
{
    public function __construct(private readonly FieldTypeCatalogInterface $fieldTypes)
    {
    }

    /**
     * @param array<string, mixed> $settings resolved
     *
     * @throws InvalidMetadataDefinition required
     * @throws InvalidFieldSettings      the formula does not fit the object's fields
     */
    public function assertValid(ObjectDefinition $object, string $name, string $type, array $settings, bool $isRequired): void
    {
        if (!$this->fieldTypes->isComputed($type)) {
            return;
        }
        if ($isRequired) {
            throw InvalidMetadataDefinition::computedRequired($name);
        }
        $fields = [];
        foreach ($object->getFields() as $field) {
            if ($field->getName() !== $name) {
                $fields[$field->getName()] = ['type' => $field->getType(), 'settings' => $field->getSettings()];
            }
        }
        $errors = $this->fieldTypes->computedErrors($object->getName(), $name, $type, $settings, $fields);
        if ([] !== $errors) {
            throw new InvalidFieldSettings($type, $errors);
        }
    }
}
