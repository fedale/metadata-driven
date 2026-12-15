<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Rule\Contract\RuleSchema;

/**
 * What a rule on an object's records may name: its fields that hold a value of their own in its
 * table, typed as rules compare them, and every variable of the rules (RuleVariablesInterface).
 */
interface RecordRuleSchemaInterface
{
    public function of(ObjectDefinitionDto $object): RuleSchema;
}
