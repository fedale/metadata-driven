<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * Every variable of every provider: their definitions, for a schema and the editor, and their
 * values for one run of a rule.
 */
interface RuleVariablesInterface
{
    /**
     * @return list<VariableDefinition>
     */
    public function definitions(): array;

    public function values(): VariableValues;
}
