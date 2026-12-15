<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A condition: a comparison, or a group of conditions of which all or any must hold. Built from
 * its JSON shape by RuleJson, checked against a RuleSchema by RuleValidatorInterface, then
 * evaluated on one record (RuleEvaluatorInterface) or compiled into SQL for many
 * (RuleSqlCompilerInterface). The module knows nothing of records, roles or permissions: what a
 * rule may name is the schema its consumer gives.
 */
interface Rule
{
}
