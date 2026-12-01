<?php

declare(strict_types=1);

namespace App\Module\FieldType\Application\Rollup;

use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\Exception\InvalidFieldValue;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\RollupSettings;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Message\Message;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The rollups against the metadata (docs/field-types.md, "rollup"):
 *
 * - the check of a rollup when its field is created or changed: its source points at its object
 *   (a relation of another object, or one of its own many-to-many fields), its field fits its
 *   function and its result, its conditions name fields of the related records with values they
 *   can hold;
 * - the fields it reads, its own object's plain, the related object's "<object>.<field>";
 * - its settings when one of them, or the related object, is renamed.
 */
final class RollupFields
{
    /**
     * @param \Closure(): MetadataRegistryInterface $metadata the registry, asked for when needed: it
     *                                                        reads the field types' catalog, which
     *                                                        reads this
     */
    public function __construct(
        #[AutowireServiceClosure(MetadataRegistryInterface::class)]
        private readonly \Closure $metadata,
        private readonly FieldTypeRegistryInterface $types,
        private readonly ?ValidatorInterface $validator = null,
    ) {
    }

    private function metadata(): MetadataRegistryInterface
    {
        return ($this->metadata)();
    }

    /**
     * @param array<string, mixed>                                               $settings resolved
     * @param array<string, array{type: string, settings: array<string, mixed>}> $fields   the object's other active fields
     *
     * @return list<Message>
     */
    public function errors(string $objectName, array $settings, array $fields): array
    {
        $rollup = RollupSettings::fromSettings($settings);
        $related = $this->related($objectName, $rollup, $fields);
        if ($related instanceof Message) {
            return [$related];
        }

        $errors = [];
        if (null !== $rollup->field) {
            $field = $related->fields[$rollup->field] ?? null;
            $kind = null === $field ? null : $this->kindOf($field);
            if (null === $field) {
                $errors[] = new Message('field_type.rollup.unknown_field', '"%object%" has no field "%field%".', ['object' => $related->name, 'field' => $rollup->field]);
            } elseif ('date' === $kind && 'date' !== $rollup->returns) {
                $errors[] = new Message('field_type.rollup.date_field', '"%field%" is a date: only its least or greatest, as a date ("returns": date).', ['field' => $rollup->field]);
            } elseif ('number' === $kind && 'date' === $rollup->returns) {
                $errors[] = new Message('field_type.rollup.number_field', '"%field%" is a number: its result is a number ("returns": number).', ['field' => $rollup->field]);
            } elseif (null === $kind) {
                $errors[] = new Message('field_type.rollup.field_not_readable', '"%field%" is neither a number nor a date: a rollup cannot read it.', ['field' => $rollup->field]);
            }
        }

        foreach ($rollup->conditions() as $i => $condition) {
            if (null === $condition) {
                continue;
            }
            $field = $related->fields[$condition['field']] ?? null;
            if (null === $field || !$field->storesColumn() || null !== $field->target() || $this->types->get($field->type)->isWriteOnly()) {
                $errors[] = new Message('field_type.rollup.condition_field', 'Condition #%position%: "%object%" has no field "%field%" a condition can test.', ['position' => $i + 1, 'object' => $related->name, 'field' => $condition['field']]);
                continue;
            }
            if (null === $condition['value'] || 'contains' === $condition['op']) {
                continue;
            }
            // A value the field could hold: read as it would be typed, then its rules (a select's
            // options among them).
            try {
                $type = $this->types->get($field->type);
                $value = $type->denormalize($condition['value'], $field->settings);
                if (null !== $this->validator && \count($this->validator->validate($value, $type->constraints($field->settings))) > 0) {
                    throw new InvalidFieldValue(new Message('field_type.rollup.condition_value', 'Condition #%position%: "%value%" is no value of "%field%".', ['position' => $i + 1, 'value' => $condition['value'], 'field' => $condition['field']]));
                }
            } catch (InvalidFieldValue) {
                $errors[] = new Message('field_type.rollup.condition_value', 'Condition #%position%: "%value%" is no value of "%field%".', ['position' => $i + 1, 'value' => $condition['value'], 'field' => $condition['field']]);
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return list<string>
     */
    public function references(string $objectName, array $settings): array
    {
        $rollup = RollupSettings::fromSettings($settings);
        $related = $this->relatedName($objectName, $rollup);

        return null === $related ? [$rollup->source] : $rollup->references($related);
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public function rename(string $objectName, array $settings, string $old, string $new): array
    {
        $rollup = RollupSettings::fromSettings($settings);
        if (!str_contains($old, '.')) {
            // A field of its own object: the many-to-many field it reads through.
            if (!$rollup->throughRelation() && $rollup->source === $old) {
                $settings['source'] = $new;
            }

            return $settings;
        }
        [$object, $oldField] = explode('.', $old, 2);
        $newField = explode('.', $new, 2)[1] ?? $oldField;
        if ($rollup->source === $old) {
            $settings['source'] = $new;
        }
        if ($this->relatedName($objectName, $rollup) !== $object) {
            return $settings;
        }
        if ($rollup->field === $oldField) {
            $settings['field'] = $newField;
        }
        $settings['where'] = array_map(
            static fn (string $line): string => (string) preg_replace('/^(\s*)'.preg_quote($oldField, '/').'(?=\s)/', '${1}'.$newField, $line),
            $rollup->where,
        );

        return $settings;
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public function renameObject(array $settings, string $old, string $new): array
    {
        $rollup = RollupSettings::fromSettings($settings);
        if ($rollup->sourceObject() === $old) {
            $settings['source'] = $new.'.'.$rollup->sourceField();
        }

        return $settings;
    }

    /**
     * The object of the related records, or what is wrong with the source.
     *
     * @param array<string, array{type: string, settings: array<string, mixed>}> $fields
     */
    private function related(string $objectName, RollupSettings $rollup, array $fields): ObjectDefinitionDto|Message
    {
        if ($rollup->throughRelation()) {
            $object = (string) $rollup->sourceObject();
            if (!$this->metadata()->hasObject($object)) {
                return new Message('field_type.rollup.unknown_object', 'There is no object "%object%".', ['object' => $object]);
            }
            $related = $this->metadata()->getObject($object);
            $relation = isset($related->fields[$rollup->sourceField()]) ? $related->fields[$rollup->sourceField()]->relation() : null;
            if (null === $relation || $relation->target !== $objectName) {
                return new Message('field_type.rollup.not_pointing_here', '"%source%" is no relation pointing at "%object%".', ['source' => $rollup->source, 'object' => $objectName]);
            }

            return $related;
        }
        $own = $fields[$rollup->source] ?? null;
        $target = $own['settings']['target'] ?? null;
        if (null === $own || 'many_to_many' !== $own['type'] || !\is_string($target) || !$this->metadata()->hasObject($target)) {
            return new Message('field_type.rollup.not_many_to_many', '"%source%" is no many-to-many field of "%object%".', ['source' => $rollup->source, 'object' => $objectName]);
        }

        return $this->metadata()->getObject($target);
    }

    private function relatedName(string $objectName, RollupSettings $rollup): ?string
    {
        if ($rollup->throughRelation()) {
            return $rollup->sourceObject();
        }
        if (!$this->metadata()->hasObject($objectName)) {
            return null;
        }
        $object = $this->metadata()->getObject($objectName);

        return isset($object->fields[$rollup->source]) ? $object->fields[$rollup->source]->manyToMany()?->target : null;
    }

    /** "number", "date", or null: a field a rollup cannot read. */
    private function kindOf(FieldDefinitionDto $field): ?string
    {
        if (!$field->storesColumn() || $this->types->get($field->type)->isWriteOnly()) {
            return null;
        }

        return match ($this->types->get($field->type)->widget($field->settings)->kind) {
            WidgetKind::Integer, WidgetKind::Number => 'number',
            WidgetKind::Date => 'date',
            default => null,
        };
    }
}
