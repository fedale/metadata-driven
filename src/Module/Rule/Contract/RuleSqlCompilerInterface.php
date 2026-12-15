<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A valid rule as SQL (PostgreSQL), selecting exactly the records RuleEvaluatorInterface lets
 * through. A comparison on a variable tests the context, not the rows: it is written TRUE or
 * FALSE, its value never reaching the query.
 */
interface RuleSqlCompilerInterface
{
    /**
     * @param string $prefix of the parameters' names, distinct from the query's own
     *
     * @throws UnsupportedRule
     */
    public function compile(Rule $rule, RuleSchema $schema, ColumnResolverInterface $columns, VariableValues $variables, string $prefix = 'rule'): SqlCondition;
}
