<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * Whether a valid rule holds on one record, in PHP. It answers as the SQL of
 * RuleSqlCompilerInterface selects: a record passes one exactly when it passes the other.
 *
 * A comparison naming a variable without a value fails, whatever its operator (except empty /
 * not_empty on the variable itself): an API key acting as a role, with no user, matches no rule
 * about the current user. A field without a value (null) passes only the negative operators
 * (Operator::holdsForNull()).
 */
interface RuleEvaluatorInterface
{
    /**
     * @param array<string, mixed> $record the values by field name; a missing field is null
     */
    public function holds(Rule $rule, array $record, RuleSchema $schema, VariableValues $variables): bool;
}
