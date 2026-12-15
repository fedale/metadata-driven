<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Dbal;

use App\Module\Access\Contract\Policy\RecordScope;
use App\Module\Access\Contract\Policy\RecordScopeInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Contract\RecordRuleSchemaInterface;
use App\Module\Rule\Contract\ColumnResolverInterface;
use App\Module\Rule\Contract\RuleSqlCompilerInterface;
use App\Module\Rule\Contract\SqlCondition;
use App\Module\Rule\Contract\UnsupportedRule;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * A record scope (RecordScopeInterface) as a condition on an object's rows, to AND in a query:
 * null for every row, FALSE for none, else the item rules compiled (SqlRuleCompiler).
 *
 * The condition is plain SQL, its values written as quoted literals rather than bound: it goes
 * into queries of every shape, positional parameters or named, and into the subqueries of a
 * select list (a rollup, a related record's label) that bind nothing. The values are only
 * booleans and strings (SqlCondition), and the identifiers come from the metadata.
 *
 * A rule that can't run in SQL, or names a field gone since, selects no row: a scope fails
 * closed, never wider.
 */
final class RecordScopeSql
{
    public function __construct(
        private readonly Connection $connection,
        private readonly FieldAccess $fields,
        private readonly RecordScopeInterface $scopes,
        private readonly RecordRuleSchemaInterface $schemas,
        private readonly RuleSqlCompilerInterface $compiler,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The rows of the object whoever reads now may read (FieldAccess::scope()): null for every row.
     *
     * @param string|null $alias of the object's table in the query; null for its own name
     */
    public function readable(ObjectDefinitionDto $object, ?string $alias = null): ?string
    {
        return $this->condition($object, $this->fields->scope($object, RecordAction::Read), $alias);
    }

    /**
     * @param string|null $alias of the object's table in the query; null for its own name
     */
    public function condition(ObjectDefinitionDto $object, ?RecordScope $scope, ?string $alias = null): ?string
    {
        if (null === $scope || $scope->isUnrestricted()) {
            return null;
        }
        if (null === $scope->rule) {
            return 'FALSE';
        }
        $qualifier = $this->connection->quoteSingleIdentifier($alias ?? $object->tableName).'.';
        $columns = new class($object, $this->connection, $qualifier) implements ColumnResolverInterface {
            public function __construct(
                private readonly ObjectDefinitionDto $object,
                private readonly Connection $connection,
                private readonly string $qualifier,
            ) {
            }

            public function column(string $field): string
            {
                // The schema names only fields with a column of their own (RecordRuleSchema).
                return $this->qualifier.$this->connection->quoteSingleIdentifier($this->object->field($field)->columnName);
            }
        };
        try {
            $condition = $this->compiler->compile($scope->rule, $this->schemas->of($object), $columns, $this->scopes->variables(), 'scope');
        } catch (UnsupportedRule $e) {
            $this->logger->warning('A record policy of "{object}" has no SQL: it selects no row.', ['object' => $object->name, 'exception' => $e]);

            return 'FALSE';
        }

        return '('.$this->inline($condition).')';
    }

    /**
     * The condition's parameters written in place, longest name first (strtr()): "scope_10"
     * before "scope_1".
     */
    private function inline(SqlCondition $condition): string
    {
        $literals = [];
        foreach ($condition->parameters as $name => $value) {
            $literals[':'.$name] = match (true) {
                null === $value => 'NULL',
                \is_bool($value) => $value ? 'TRUE' : 'FALSE',
                // Bound as strings (SqlCondition), numbers too: quoted, never a bare number.
                \is_scalar($value) || $value instanceof \Stringable => $this->connection->quote((string) $value),
                default => throw new \LogicException(\sprintf('No SQL literal for a value of type %s.', get_debug_type($value))),
            };
        }

        return strtr($condition->sql, $literals);
    }
}
