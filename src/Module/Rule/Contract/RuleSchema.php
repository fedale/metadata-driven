<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * What a rule may name: the fields of what it tests and the variables of its context. The
 * consumer builds it (the fields of an object, the variables of RuleVariablesInterface).
 */
final readonly class RuleSchema
{
    /** @var array<string, SchemaField> */
    public array $fields;

    /** @var array<string, VariableDefinition> */
    public array $variables;

    /**
     * @param list<SchemaField>        $fields
     * @param list<VariableDefinition> $variables
     */
    public function __construct(array $fields, array $variables = [])
    {
        $byName = [];
        foreach ($fields as $field) {
            $byName[$field->name] = $field;
        }
        $this->fields = $byName;
        $byName = [];
        foreach ($variables as $variable) {
            $byName[$variable->name] = $variable;
        }
        $this->variables = $byName;
    }

    /**
     * The type of what a reference names, null when the schema has no such field or variable.
     */
    public function typeOf(Reference $reference): ?ValueType
    {
        return $reference->variable
            ? ($this->variables[$reference->name] ?? null)?->type
            : ($this->fields[$reference->name] ?? null)?->type;
    }
}
