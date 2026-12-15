<?php

declare(strict_types=1);

namespace App\Module\Rule\UI;

use App\Module\Rule\Contract\Operator;
use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\Contract\SchemaField;
use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableDefinition;

/**
 * A schema as the rule editor reads it, and back: the widget gets the fields and variables of
 * its form, and posts them with the rule when it asks for its description (RuleDescribeController).
 *
 * Choices travel as a list of {value, label}, so their order survives JSON. A variable carries
 * its label key, which the describer translates, and its translated title, which the editor shows.
 */
final class RuleEditorSchema
{
    /**
     * @param callable(string): string $translate a variable's label key to its text
     *
     * @return array{fields: list<array<string, mixed>>, variables: list<array<string, string>>}
     */
    public static function encode(RuleSchema $schema, callable $translate): array
    {
        return [
            'fields' => array_values(array_map(static fn (SchemaField $field): array => [
                'name' => $field->name,
                'label' => $field->label,
                'type' => $field->type->value,
                'choices' => array_map(
                    static fn (string|int $value, string $label): array => ['value' => (string) $value, 'label' => $label],
                    array_keys($field->choices),
                    array_values($field->choices),
                ),
            ], $schema->fields)),
            'variables' => array_values(array_map(static fn (VariableDefinition $variable): array => [
                'name' => $variable->name,
                'label' => $variable->label,
                'title' => $translate($variable->label),
                'type' => $variable->type->value,
            ], $schema->variables)),
        ];
    }

    /**
     * @throws \InvalidArgumentException data of another shape, an unknown type, a variable's
     *                                   name that is none
     */
    public static function decode(mixed $data): RuleSchema
    {
        if (!\is_array($data)) {
            throw new \InvalidArgumentException('A rule schema is an object of fields and variables.');
        }
        $fields = [];
        foreach (self::list($data['fields'] ?? []) as $field) {
            $choices = [];
            foreach (self::list($field['choices'] ?? []) as $choice) {
                $choices[self::text($choice, 'value')] = self::text($choice, 'label');
            }
            $fields[] = new SchemaField(self::text($field, 'name'), self::text($field, 'label'), self::type($field), $choices);
        }
        $variables = [];
        foreach (self::list($data['variables'] ?? []) as $variable) {
            $variables[] = new VariableDefinition(self::text($variable, 'name'), self::text($variable, 'label'), self::type($variable));
        }

        return new RuleSchema($fields, $variables);
    }

    /**
     * The operators of every type, and the editor's labels for them.
     *
     * @param callable(string): string $translate
     *
     * @return array{types: array<string, list<string>>, operators: array<string, string>}
     */
    public static function operators(callable $translate): array
    {
        $types = [];
        foreach (ValueType::cases() as $type) {
            $types[$type->value] = array_map(static fn (Operator $operator): string => $operator->value, $type->operators());
        }
        $labels = [];
        foreach (Operator::cases() as $operator) {
            $labels[$operator->value] = $translate('rule.describe.operator.'.$operator->value);
        }

        return ['types' => $types, 'operators' => $labels];
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function list(mixed $items): array
    {
        if (!\is_array($items) || !array_is_list($items)) {
            throw new \InvalidArgumentException('The fields, variables and choices of a rule schema are lists.');
        }

        return array_map(static fn (mixed $item): array => \is_array($item) ? $item : throw new \InvalidArgumentException('An entry of a rule schema is an object.'), $items);
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function text(array $entry, string $key): string
    {
        $value = $entry[$key] ?? null;

        return \is_string($value) ? $value : throw new \InvalidArgumentException(\sprintf('An entry of a rule schema has no "%s".', $key));
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function type(array $entry): ValueType
    {
        return ValueType::tryFrom(self::text($entry, 'type'))
            ?? throw new \InvalidArgumentException(\sprintf('There is no rule value type "%s".', self::text($entry, 'type')));
    }
}
