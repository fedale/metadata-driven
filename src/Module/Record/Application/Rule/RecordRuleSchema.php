<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Rule;

use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\RecordRuleSchemaInterface;
use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Module\Rule\Contract\SchemaField;
use App\Module\Rule\Contract\ValueType;

/**
 * An object's fields as a rule's schema, typed from the widget of their field type: what is typed
 * as text is compared as text, a choice keeps its labels, a relation is its target's id.
 *
 * Left out: the fields with no column of their own (a many-to-many, a rollup), computed ones (a
 * formula), files, and write-only ones (a password), none of which a row can be selected on in
 * SQL; and the archived fields, which forms no longer show.
 */
final class RecordRuleSchema implements RecordRuleSchemaInterface
{
    public function __construct(
        private readonly FieldTypeRegistryInterface $types,
        private readonly RuleVariablesInterface $variables,
    ) {
    }

    public function of(ObjectDefinitionDto $object): RuleSchema
    {
        $fields = [];
        foreach ($object->fields as $field) {
            $schemaField = $this->field($field);
            if (null !== $schemaField) {
                $fields[] = $schemaField;
            }
        }

        return new RuleSchema($fields, $this->variables->definitions());
    }

    private function field(FieldDefinitionDto $field): ?SchemaField
    {
        if (!$field->storesColumn() || $field->isComputed()) {
            return null;
        }
        $type = $this->types->get($field->type);
        if ($type->isWriteOnly() || $type->isComputed()) {
            return null;
        }
        $widget = $type->widget($field->settings);
        $valueType = match ($widget->kind) {
            WidgetKind::Integer, WidgetKind::Number => ValueType::Number,
            WidgetKind::Boolean => ValueType::Boolean,
            WidgetKind::Date => ValueType::Date,
            WidgetKind::DateTime => ValueType::DateTime,
            WidgetKind::Time => ValueType::Time,
            WidgetKind::Choice => ValueType::Choice,
            WidgetKind::Relation => $widget->isMultiple() ? null : ValueType::Id,
            WidgetKind::Tags => ValueType::List,
            WidgetKind::Media, WidgetKind::Password => null,
            default => ValueType::Text,
        };

        return null === $valueType ? null : new SchemaField($field->name, $field->label, $valueType, ValueType::Choice === $valueType ? $widget->choices() : []);
    }
}
