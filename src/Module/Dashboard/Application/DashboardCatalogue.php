<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Domain\Model\FilterType;
use App\Module\Dashboard\Domain\Model\PeriodPreset;
use App\Module\Dashboard\Domain\Model\TileType;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Module\Rule\Contract\VariableDefinition;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * What the visual editor offers to choose from: the objects with their fields and what each can be
 * used for, the types of tile with their keys and limits, the operators, the roles. Only to offer:
 * what is saved is checked by DashboardAdministration, whoever wrote it.
 *
 * @phpstan-type Field array{label: string, date: bool, number: bool, groupable: bool, shown: bool, target: string|null, choices: list<array{value: string, label: string}>}
 */
final readonly class DashboardCatalogue
{
    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private FieldTypeRegistryInterface $fieldTypes,
        private DashboardFields $fields,
        private WorkspaceRolesInterface $roles,
        private RuleVariablesInterface $variables,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $types = [];
        foreach (TileType::cases() as $type) {
            $types[$type->value] = ['keys' => $type->keys(), 'chart' => $type->isChart(), 'width' => $type->defaultWidth(), 'limit' => $type->defaultLimit(), 'maxLimit' => $type->maxLimit()];
        }

        return [
            'objects' => $this->objects(),
            'types' => $types,
            'filterTypes' => array_column(FilterType::cases(), 'value'),
            'operators' => RecordFilter::OPERATORS,
            'periods' => array_keys(RecordGrouping::PERIODS),
            'presets' => array_column(PeriodPreset::cases(), 'value'),
            'roles' => array_keys($this->roles->roles()),
            'variables' => array_map(static fn (VariableDefinition $variable): string => '$'.$variable->name, $this->variables->definitions()),
            'maxTiles' => DashboardYaml::MAX_TILES,
            'maxFilters' => DashboardYaml::MAX_FILTERS,
            'maxColumns' => DashboardYaml::MAX_COLUMNS,
        ];
    }

    /**
     * @return array<string, array{label: string, fields: array<string, Field>}> by name, sorted on
     *                                                                           their label
     */
    private function objects(): array
    {
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            $objects[$object->name] = ['label' => $object->labelPlural, 'fields' => array_map($this->field(...), $object->fields)];
        }
        uasort($objects, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $objects;
    }

    /**
     * @return Field
     */
    private function field(FieldDefinitionDto $field): array
    {
        $kind = $this->fieldTypes->get($field->type)->widget($field->settings)->kind;
        // One value, in a column: what the search groups and filters on.
        $single = $field->storesColumn() && !\in_array($kind, [WidgetKind::Tags, WidgetKind::Media, WidgetKind::Password], true);
        $choices = [];
        foreach ($this->fields->choices($field) as $value => $label) {
            $choices[] = ['value' => (string) $value, 'label' => $label];
        }

        return [
            'label' => $field->label,
            'date' => $single && $this->fields->isDate($field),
            'number' => $single && \in_array($kind, [WidgetKind::Integer, WidgetKind::Number], true),
            'groupable' => $single,
            'shown' => !\in_array($field->type, DashboardTiles::NOT_SHOWN, true),
            'target' => $single ? $field->relation()?->target : null,
            'choices' => $choices,
        ];
    }
}
