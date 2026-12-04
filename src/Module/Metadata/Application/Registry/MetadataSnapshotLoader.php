<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Registry;

use App\Module\Metadata\Application\FieldReach;
use App\Module\Metadata\Contract\Dto\FieldConditionDto;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\GridColumnDto;
use App\Module\Metadata\Contract\Dto\GridViewDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\RollupSettings;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Domain\Model\FieldDefinition;
use App\Module\Metadata\Domain\Model\ObjectDefinition;
use App\Module\Metadata\Domain\Model\ViewDefinition;
use App\Module\Metadata\Domain\Repository\ObjectDefinitionRepository;

/**
 * Builds the full metadata snapshot from storage, without any caching.
 */
final class MetadataSnapshotLoader
{
    public function __construct(
        private readonly ObjectDefinitionRepository $objects,
        private readonly FieldTypeCatalogInterface $fieldTypes,
        private readonly FieldReach $reach,
    ) {
    }

    /**
     * @return array<string, ObjectDefinitionDto> the active objects, keyed by name
     */
    public function load(): array
    {
        return $this->loadWhere(true);
    }

    /**
     * @return array<string, ObjectDefinitionDto> the archived objects, keyed by name
     */
    public function loadArchived(): array
    {
        return $this->loadWhere(false);
    }

    /**
     * @return array<string, ObjectDefinitionDto>
     */
    private function loadWhere(bool $active): array
    {
        $snapshot = [];
        foreach ($this->objects->findAll() as $object) {
            if ($object->isActive() === $active) {
                $snapshot[$object->getName()] = $this->mapObject($object);
            }
        }

        return $this->withReadGuards($snapshot);
    }

    /**
     * Each field with the fields whose read permission reading it takes: itself when restricted
     * for reading, and, for a formula or a rollup, the guards of every field it reads, so that
     * salary * 12, or the sum of the salaries, is no way round a restricted salary.
     *
     * @param array<string, ObjectDefinitionDto> $snapshot
     *
     * @return array<string, ObjectDefinitionDto>
     */
    private function withReadGuards(array $snapshot): array
    {
        $references = function (string $objectName, string $fieldName) use ($snapshot): ?array {
            $field = $snapshot[$objectName]->fields[$fieldName] ?? null;
            if (null === $field) {
                return null;
            }
            // A rollup through a many-to-many field reads the fields of its target, which the
            // catalog would find in the metadata registry: loading it again, from here, without
            // end. The snapshot being built has it.
            if (RollupSettings::FIELD_TYPE === $field->type) {
                $rollup = RollupSettings::fromSettings($field->settings);
                $related = $rollup->sourceObject() ?? ($snapshot[$objectName]->fields[$rollup->source] ?? null)?->manyToMany()?->target;

                return null === $related ? [$rollup->source] : $rollup->references($related);
            }

            return $this->fieldTypes->computedReferences($objectName, $field->type, $field->settings);
        };
        foreach ($snapshot as $objectName => $object) {
            $fields = [];
            foreach ($object->fields as $fieldName => $field) {
                $guards = array_values(array_filter(
                    $this->reach->of($objectName, $fieldName, $references),
                    static function (string $key) use ($snapshot): bool {
                        [$object, $field] = explode('.', $key, 2);

                        return FieldRestriction::Read === $snapshot[$object]->fields[$field]->restriction;
                    },
                ));
                sort($guards);
                $fields[$fieldName] = $field->withReadGuards($guards);
            }
            $snapshot[$objectName] = $object->withFields($fields);
        }

        return $snapshot;
    }

    private function mapObject(ObjectDefinition $object): ObjectDefinitionDto
    {
        $fields = [];
        foreach ($object->getFields() as $field) {
            $fields[$field->getName()] = $this->mapField($field);
        }
        $archived = [];
        foreach ($object->getArchivedFields() as $field) {
            $archived[$field->getName()] = $this->mapField($field);
        }

        return new ObjectDefinitionDto(
            $object->getId()->toRfc4122(),
            $object->getName(),
            $object->getLabelSingular(),
            $object->getLabelPlural(),
            $object->getTableName(),
            $object->getIcon(),
            $object->isSystem(),
            $object->isActive(),
            $fields,
            $object->getSearchHandler(),
            $object->getSearchFields(),
            $object->getLabelField(),
            array_map($this->mapView(...), $object->getViews()),
            $archived,
            $object->getUniqueTogether(),
            $object->getKeyType(),
        );
    }

    private function mapField(FieldDefinition $field): FieldDefinitionDto
    {
        return new FieldDefinitionDto(
            $field->getId()->toRfc4122(),
            $field->getName(),
            $field->getColumnName(),
            $field->getType(),
            $field->getLabel(),
            $field->isRequired(),
            $field->isUnique(),
            // A setting added to a type after the field was created takes its default.
            $field->getSettings() + $this->fieldTypes->defaultSettings($field->getType()),
            $field->getPosition(),
            $field->isSystem(),
            null === $field->getCondition() ? null : new FieldConditionDto($field->getCondition()['field'], $field->getCondition()['values']),
            $field->getRestriction(),
        );
    }

    private function mapView(ViewDefinition $view): ViewDefinitionDto
    {
        return new ViewDefinitionDto(
            $view->getId()->toRfc4122(),
            $view->getKind(),
            $view->getName(),
            $view->getSource(),
            $view->isDefault(),
            null === $view->getDefinition() ? null : self::mapGrid($view->getDefinition()),
        );
    }

    /**
     * @param array<string, mixed> $definition as compiled by GridViewCompiler
     */
    private static function mapGrid(array $definition): GridViewDto
    {
        $columns = [];
        foreach (\is_array($definition['columns'] ?? null) ? $definition['columns'] : [] as $column) {
            if (!\is_array($column) || !\is_string($column['key'] ?? null)) {
                continue;
            }
            /** @var array<string, mixed> $options compiled: a map */
            $options = \is_array($column['options'] ?? null) ? $column['options'] : [];
            $columns[] = new GridColumnDto(
                $column['key'],
                \is_string($column['field'] ?? null) ? $column['field'] : null,
                \is_string($column['template'] ?? null) ? $column['template'] : null,
                \is_array($column['sources'] ?? null) ? array_values(array_filter($column['sources'], is_string(...))) : [],
                \is_string($column['label'] ?? null) ? $column['label'] : null,
                \is_string($column['renderer'] ?? null) ? $column['renderer'] : null,
                $options,
                true === ($column['hidden'] ?? false),
                false !== ($column['sortable'] ?? true),
                false !== ($column['filter'] ?? true),
            );
        }
        $sort = [];
        foreach (\is_array($definition['sort'] ?? null) ? $definition['sort'] : [] as $key => $direction) {
            if (\is_string($key) && \in_array($direction, ['asc', 'desc'], true)) {
                $sort[$key] = $direction;
            }
        }

        return new GridViewDto($columns, $sort, \is_int($definition['pageSize'] ?? null) ? $definition['pageSize'] : null);
    }
}
