<?php

declare(strict_types=1);

namespace App\Module\Admin\UI;

use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FileListSettings;
use App\Module\Metadata\Contract\Dto\FormNodeDto;
use App\Module\Metadata\Contract\Dto\ManyToManySettings;
use App\Module\Metadata\Contract\Dto\RelationSettings;
use App\Module\Metadata\Contract\Dto\RollupSettings;
use App\Module\Metadata\Contract\LayoutBlocksInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;

/**
 * What the visual editor of a form offers to choose from: every object with its fields and where its
 * relations point, which tells the sections a node may have. Only to offer: what is saved is
 * checked by the metadata, whoever wrote it.
 */
final readonly class FormEditor
{
    /** No service field: they point at records, keep a file, or are computed from a record. */
    private const array NOT_SERVICE = [RelationSettings::FIELD_TYPE, ManyToManySettings::FIELD_TYPE, FileListSettings::FIELD_TYPE, RollupSettings::FIELD_TYPE, FieldDefinitionDto::FORMULA_TYPE];

    public function __construct(
        private MetadataRegistryInterface $metadata,
        private FieldTypeRegistryInterface $fieldTypes,
        private FieldTypeTexts $typeTexts,
        private LayoutBlocksInterface $blocks,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function catalogue(): array
    {
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            $fields = [];
            foreach ($object->fields as $field) {
                $fields[$field->name] = [
                    'label' => $field->label,
                    'type' => $this->typeTexts->label($this->fieldTypes->get($field->type)),
                    'required' => $field->isRequired,
                    'system' => $field->isSystem,
                    'unique' => $field->isUnique,
                    'target' => $field->relation()?->target,
                ];
            }
            // A map even when empty: a list would be read as an array by the editor.
            $objects[$object->name] = ['label' => $object->labelSingular, 'plural' => $object->labelPlural, 'fields' => (object) $fields];
        }
        ksort($objects);
        $types = [];
        foreach ($this->fieldTypes->all() as $type) {
            if (!\in_array($type->name(), self::NOT_SERVICE, true)) {
                $types[$type->name()] = $this->typeTexts->label($type);
            }
        }

        return [
            'objects' => (object) $objects,
            'serviceTypes' => $types,
            'blocks' => (object) $this->blocks->placeable(),
            'maxLevels' => FormNodeDto::MAX_SECTION_LEVELS,
            'maxColumns' => FormNodeDto::MAX_COLUMNS,
            'maxLabel' => FormNodeDto::MAX_LABEL_LENGTH,
            'maxDescription' => FormNodeDto::MAX_DESCRIPTION_LENGTH,
        ];
    }
}
