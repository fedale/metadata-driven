<?php

declare(strict_types=1);

namespace App\Module\Admin\UI;

use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\GridBoardDto;
use App\Module\Metadata\Contract\Dto\GridViewDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\GridOptionCatalogInterface;
use App\Module\Metadata\Contract\GridRendererCatalogInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the visual editor of a grid view offers to choose from, and what a new view starts with.
 * Only to offer: what is saved is checked by the metadata, whoever wrote it.
 */
final readonly class GridViewEditor
{
    public function __construct(
        private FieldTypeRegistryInterface $fieldTypes,
        private FieldTypeTexts $typeTexts,
        private GridRendererCatalogInterface $renderers,
        private GridOptionCatalogInterface $options,
        private TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
    ) {
    }

    /**
     * Every field of the object, to take away from; the system ones are in the grid as it is,
     * hidden, and a write-only one cannot be shown.
     */
    public function start(ObjectDefinitionDto $object): string
    {
        $names = [];
        foreach ($object->fields as $field) {
            if (!$field->isSystem && !$this->fieldTypes->get($field->type)->isWriteOnly()) {
                $names[] = $field->name;
            }
        }

        return Yaml::dump(['columns' => $names], 2, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
    }

    /**
     * @return array<string, mixed>
     */
    public function catalogue(ObjectDefinitionDto $object): array
    {
        $fields = [];
        foreach ($object->fields as $field) {
            if (!$this->fieldTypes->get($field->type)->isWriteOnly()) {
                $fields[$field->name] = $this->field($field);
            }
        }
        $renderers = [];
        foreach ($this->renderers->names() as $name) {
            $options = [];
            foreach ($this->renderers->options($name) as $option) {
                $options[] = ['label' => $this->text('options.'.$option->name, $option->name)] + get_object_vars($option);
            }
            $renderers[$name] = ['label' => $this->text('renderers.'.$name, $name), 'options' => $options];
        }

        $groups = [];
        foreach ($this->options->options() as $option) {
            $groups[$option->group] ??= ['name' => $option->group, 'label' => $this->translator->trans('record.grid_settings.group.'.$option->group), 'options' => []];
            $groups[$option->group]['options'][] = get_object_vars($option);
        }

        return [
            // A map even when empty: a list would be read as an array by the editor.
            'fields' => (object) $fields,
            'renderers' => (object) $renderers,
            'gridOptions' => array_values($groups),
            'mainLocale' => $this->defaultLocale,
            'sortColumns' => GridViewDto::SYSTEM_SORT_COLUMNS,
            'maxPageSize' => GridViewDto::MAX_PAGE_SIZE,
            'maxPriority' => GridViewDto::MAX_PRIORITY,
            'maxLabel' => GridViewDto::MAX_LABEL_LENGTH,
            'maxTemplate' => GridViewDto::MAX_TEMPLATE_LENGTH,
        ];
    }

    /**
     * @return array{label: string, type: string, sortable: bool, joinable: bool, lanes: bool, numeric: bool, unit: bool, choices: list<array{value: string, label: string}>}
     */
    private function field(FieldDefinitionDto $field): array
    {
        $type = $this->fieldTypes->get($field->type);
        $choices = [];
        $widget = $type->widget($field->settings);
        foreach ($widget->choices() as $value => $label) {
            $choices[] = ['value' => (string) $value, 'label' => $label];
        }

        return [
            'label' => $field->label,
            'type' => $this->typeTexts->label($type),
            'sortable' => $type->isSortable(),
            // In the template of a virtual column: a value with a text of its own.
            'joinable' => $type->isSortable() && null === $field->relation(),
            // On a board: its values as lanes, itself as the number totalled, or as what tells the amounts apart.
            'lanes' => \in_array($field->type, GridBoardDto::GROUP_TYPES, true) && \count($choices) <= GridBoardDto::MAX_LANES,
            'numeric' => \in_array($widget->kind, [WidgetKind::Integer, WidgetKind::Number], true),
            'unit' => \in_array($field->type, GridBoardDto::TOTAL_BY_TYPES, true),
            'choices' => $choices,
        ];
    }

    /** The name itself for a renderer or an option without a text yet. */
    private function text(string $key, string $name): string
    {
        $id = 'admin.view.editor.'.$key;
        $text = $this->translator->trans($id);

        return $text === $id ? $name : $text;
    }
}
