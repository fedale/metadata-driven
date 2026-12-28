<?php

declare(strict_types=1);

namespace App\Module\Admin\UI;

use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\LayoutBlocksInterface;

/**
 * What the visual editor of a form view offers to place, and what a new view starts with. Only to
 * offer: what is saved is checked by the metadata, whoever wrote it.
 */
final readonly class FormViewEditor
{
    public function __construct(
        private FieldTypeRegistryInterface $fieldTypes,
        private FieldTypeTexts $typeTexts,
        private LayoutBlocksInterface $blocks,
    ) {
    }

    /**
     * Every field of the object in one group, to split into others; the system ones follow the layout.
     * As assets/form_view/model.js writes it.
     */
    public function start(ObjectDefinitionDto $object): string
    {
        $lines = [];
        foreach ($object->fields as $field) {
            if (!$field->isSystem) {
                $lines[] = '    {'.$field->name.'}';
            }
        }

        return [] === $lines ? '' : implode("\n", ['<fieldset>', '    <legend>'.htmlspecialchars($object->labelSingular, \ENT_NOQUOTES).'</legend>', ...$lines, '</fieldset>']);
    }

    /**
     * @return array{fields: object, blocks: object} by name, the fields in the order of the form
     */
    public function catalogue(ObjectDefinitionDto $object): array
    {
        $fields = [];
        foreach ($object->fields as $field) {
            $fields[$field->name] = ['label' => $field->label, 'type' => $this->typeTexts->label($this->fieldTypes->get($field->type)), 'required' => $field->isRequired];
        }

        // A map even when empty: a list would be read as an array by the editor.
        return ['fields' => (object) $fields, 'blocks' => (object) $this->blocks->placeable()];
    }
}
