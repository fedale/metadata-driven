<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\FieldPath;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The fields a dashboard names, found through the relations, and what they are to it: a date, a
 * list of options. The labels are in the reader's language.
 */
final readonly class DashboardFields
{
    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private FieldTypeRegistryInterface $fieldTypes,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The object the field of a path belongs to: the one given, or the one the relation points at.
     */
    public function holder(string $object, FieldPath $path): ?ObjectDefinitionDto
    {
        $name = null === $path->via ? $object : $this->target($object, $path->via);

        return null !== $name && $this->metadata->hasObject($name) ? $this->metadata->getObject($name) : null;
    }

    public function find(string $object, FieldPath $path): ?FieldDefinitionDto
    {
        return $this->holder($object, $path)->fields[$path->field] ?? null;
    }

    /**
     * The object a relation field points at; null for a field that is none.
     */
    public function target(string $object, string $relation): ?string
    {
        $field = $this->metadata->hasObject($object) ? $this->metadata->getObject($object)->fields[$relation] ?? null : null;

        return $field?->relation()?->target;
    }

    /** Whether it holds one value, in a column: what records are grouped and filtered on. */
    public function isGroupable(FieldDefinitionDto $field): bool
    {
        return $field->storesColumn() && !\in_array($this->kind($field), [WidgetKind::Tags, WidgetKind::Media, WidgetKind::Password], true);
    }

    public function isNumber(FieldDefinitionDto $field): bool
    {
        return \in_array($this->kind($field), [WidgetKind::Integer, WidgetKind::Number], true);
    }

    public function hasDecimals(FieldDefinitionDto $field): bool
    {
        return WidgetKind::Number === $this->kind($field);
    }

    /** A formula may give a date too. */
    public function isDate(FieldDefinitionDto $field): bool
    {
        return \in_array($this->kind($field), [WidgetKind::Date, WidgetKind::DateTime], true);
    }

    /**
     * The options of a select or a status, yes and no; none for any other field.
     *
     * @return array<array-key, string> value => label
     */
    public function choices(FieldDefinitionDto $field): array
    {
        $widget = $this->fieldTypes->get($field->type)->widget($field->settings);

        return match ($widget->kind) {
            WidgetKind::Boolean => ['true' => $this->translator->trans('dashboard.yes'), 'false' => $this->translator->trans('dashboard.no')],
            WidgetKind::Choice => $widget->choices(),
            default => [],
        };
    }

    private function kind(FieldDefinitionDto $field): WidgetKind
    {
        return $this->fieldTypes->get($field->type)->widget($field->settings)->kind;
    }
}
