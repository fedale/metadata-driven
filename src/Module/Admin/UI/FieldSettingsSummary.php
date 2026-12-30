<?php

declare(strict_types=1);

namespace App\Module\Admin\UI;

use App\Module\FieldType\Contract\Dto\SettingDefinition;
use App\Module\FieldType\Contract\Dto\SettingKind;
use App\Module\FieldType\Contract\FieldTypeInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Twig\Attribute\AsTwigFunction;

/**
 * The settings of a field to read, in the list of an object's fields: by the names and the choices
 * its form shows, in their order. A setting left empty, or a box not ticked, is left out.
 */
final class FieldSettingsSummary
{
    /** The options, states or labels named before "+3". */
    private const int NAMED = 5;

    public function __construct(
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly FieldTypeTexts $texts,
    ) {
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return list<array{label: string, value: ?string}> no value: a box ticked, its label says it all
     */
    #[AsTwigFunction('field_settings_summary')]
    public function of(FieldTypeInterface $type, array $settings): array
    {
        $lines = [];
        foreach ($type->settingDefinitions() as $definition) {
            $value = $settings[$definition->key] ?? null;
            if (null === $value || '' === $value || [] === $value || false === $value) {
                continue;
            }
            $lines[] = [
                'label' => $this->texts->settingLabel($type, $definition),
                'value' => true === $value ? null : $this->value($type, $definition, $value),
            ];
        }

        return $lines;
    }

    private function value(FieldTypeInterface $type, SettingDefinition $definition, mixed $value): string
    {
        if (\is_array($value)) {
            return self::listed($value);
        }
        $value = \is_scalar($value) ? (string) $value : '';
        if (SettingKind::ObjectName === $definition->kind) {
            return $this->metadata->hasObject($value) ? $this->metadata->getObject($value)->labelPlural : $value;
        }
        $choices = \is_array($definition->options['choices'] ?? null) ? $definition->options['choices'] : [];

        return SettingKind::Choice === $definition->kind && \is_string($choices[$value] ?? null)
            ? $this->texts->settingChoice($type, $definition, $value, $choices[$value])
            : $value;
    }

    /**
     * Options, states and transitions by their labels; texts as they are.
     *
     * @param array<mixed> $items
     */
    private static function listed(array $items): string
    {
        $names = [];
        foreach ($items as $item) {
            $name = \is_array($item) ? ($item['label'] ?? $item['value'] ?? $item['name'] ?? null) : $item;
            if (\is_scalar($name)) {
                $names[] = (string) $name;
            }
        }
        $more = \count($names) - self::NAMED;

        // One more than the limit is named too: "+1" takes as much room as its name.
        return $more > 1 ? implode(', ', \array_slice($names, 0, self::NAMED)).' +'.$more : implode(', ', $names);
    }
}
