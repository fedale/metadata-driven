<?php

declare(strict_types=1);

namespace App\Module\FieldType\Application;

use App\Module\FieldType\Application\Formula\FormulaFields;
use App\Module\FieldType\Application\Rollup\RollupFields;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\FieldType\Domain\Type\FormulaFieldType;
use App\Module\Metadata\Contract\Dto\RollupSettings;
use App\Module\Metadata\Contract\Exception\InvalidFieldSettings;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;

/**
 * Adapter exposing the field type registry through the port owned by the Metadata module.
 */
final class MetadataFieldTypeCatalog implements FieldTypeCatalogInterface
{
    public function __construct(
        private readonly FieldTypeRegistryInterface $registry,
        private readonly FormulaFields $formulas,
        private readonly RollupFields $rollups,
    ) {
    }

    public function isComputed(string $type): bool
    {
        return $this->registry->has($type) && $this->registry->get($type)->isComputed();
    }

    public function computedErrors(string $objectName, string $name, string $type, array $settings, array $fields): array
    {
        return match ($type) {
            FormulaFieldType::NAME => $this->formulas->errors($name, $settings, $fields),
            RollupSettings::FIELD_TYPE => $this->rollups->errors($objectName, $settings, $fields),
            default => [],
        };
    }

    public function computedReferences(string $objectName, string $type, array $settings): array
    {
        return match ($type) {
            FormulaFieldType::NAME => $this->formulas->references($settings),
            RollupSettings::FIELD_TYPE => $this->rollups->references($objectName, $settings),
            default => [],
        };
    }

    public function renameComputedReference(string $objectName, string $type, array $settings, string $old, string $new): array
    {
        return match ($type) {
            // A formula reads its own object's fields only.
            FormulaFieldType::NAME => str_contains($old, '.') ? $settings : $this->formulas->rename($settings, $old, $new),
            RollupSettings::FIELD_TYPE => $this->rollups->rename($objectName, $settings, $old, $new),
            default => $settings,
        };
    }

    public function renameComputedObject(string $type, array $settings, string $old, string $new): array
    {
        return RollupSettings::FIELD_TYPE === $type ? $this->rollups->renameObject($settings, $old, $new) : $settings;
    }

    public function supports(string $type): bool
    {
        return $this->registry->has($type);
    }

    public function names(): array
    {
        return array_keys($this->registry->all());
    }

    public function defaultValue(string $type, array $settings): mixed
    {
        return $this->registry->has($type) ? $this->registry->get($type)->defaultValue($settings) : null;
    }

    public function defaultSettings(string $type): array
    {
        return $this->registry->has($type) ? $this->registry->get($type)->defaultSettings() : [];
    }

    public function fixedSettings(string $type): array
    {
        if (!$this->registry->has($type)) {
            return [];
        }
        $fixed = [];
        foreach ($this->registry->get($type)->settingDefinitions() as $definition) {
            if ($definition->fixed) {
                $fixed[] = $definition->key;
            }
        }

        return $fixed;
    }

    public function conditionValues(string $type, array $settings): ?array
    {
        if (!$this->registry->has($type)) {
            return null;
        }
        $widget = $this->registry->get($type)->widget($settings);

        return match ($widget->kind) {
            WidgetKind::Choice => array_map(strval(...), array_keys($widget->choices())),
            WidgetKind::Boolean => ['true', 'false'],
            default => null,
        };
    }

    public function isWriteOnly(string $type): bool
    {
        return $this->registry->has($type) && $this->registry->get($type)->isWriteOnly();
    }

    public function supportsUnique(string $type): bool
    {
        return $this->registry->has($type) && $this->registry->get($type)->supportsUnique();
    }

    public function isSortable(string $type): bool
    {
        return $this->registry->has($type) && $this->registry->get($type)->isSortable();
    }

    public function isSearchable(string $type): bool
    {
        return $this->registry->has($type) && $this->registry->get($type)->isSearchable();
    }

    public function isNumeric(string $type, array $settings): bool
    {
        return $this->registry->has($type) && \in_array($this->registry->get($type)->widget($settings)->kind, [WidgetKind::Integer, WidgetKind::Number], true);
    }

    public function resolveSettings(string $type, array $settings): array
    {
        $fieldType = $this->registry->get($type);
        $errors = $fieldType->validateSettings($settings);
        if ([] !== $errors) {
            throw new InvalidFieldSettings($type, $errors);
        }

        return $settings + $fieldType->defaultSettings();
    }
}
