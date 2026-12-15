<?php

declare(strict_types=1);

namespace App\Module\Rule\Application;

use App\Module\Rule\Contract\ColumnResolverInterface;
use App\Module\Rule\Contract\Comparison;
use App\Module\Rule\Contract\Connector;
use App\Module\Rule\Contract\Group;
use App\Module\Rule\Contract\Operator;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\Rule;
use App\Module\Rule\Contract\RuleEvaluatorInterface;
use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\Contract\RuleSqlCompilerInterface;
use App\Module\Rule\Contract\SqlCondition;
use App\Module\Rule\Contract\UnsupportedRule;
use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableValues;
use App\Module\Rule\Domain\TypedValue;

/**
 * The rule in PostgreSQL. Every answer here has its twin in PhpRuleEvaluator: change one,
 * change both (RuleEvaluatorsAgreeTest runs both on the same rows).
 *
 * A comparison never yields NULL: the positive ones are wrapped in COALESCE(…, FALSE), the
 * negative ones say what a missing value does, so a rule stays two-valued inside NOT or OR.
 */
final class SqlRuleCompiler implements RuleSqlCompilerInterface
{
    private const array CASTS = [
        ValueType::Number->value => 'NUMERIC',
        ValueType::Date->value => 'DATE',
        ValueType::DateTime->value => 'TIMESTAMPTZ',
        ValueType::Time->value => 'TIME',
    ];

    private const array COMPARE = [
        Operator::Lt->value => '<',
        Operator::Lte->value => '<=',
        Operator::Gt->value => '>',
        Operator::Gte->value => '>=',
    ];

    public function __construct(private readonly RuleEvaluatorInterface $evaluator)
    {
    }

    public function compile(Rule $rule, RuleSchema $schema, ColumnResolverInterface $columns, VariableValues $variables, string $prefix = 'rule'): SqlCondition
    {
        $parameters = [];
        $types = [];
        $sql = $this->node($rule, $schema, $columns, $variables, $prefix, $parameters, $types);

        return new SqlCondition($sql, $parameters, $types);
    }

    /**
     * @param array<string, mixed>  $parameters
     * @param array<string, string> $types
     */
    private function node(Rule $rule, RuleSchema $schema, ColumnResolverInterface $columns, VariableValues $variables, string $prefix, array &$parameters, array &$types): string
    {
        if ($rule instanceof Group) {
            if ([] === $rule->rules) {
                return Connector::All === $rule->connector ? 'TRUE' : 'FALSE';
            }
            $parts = [];
            foreach ($rule->rules as $nested) {
                $parts[] = $this->node($nested, $schema, $columns, $variables, $prefix, $parameters, $types);
            }

            return '('.implode(Connector::All === $rule->connector ? ' AND ' : ' OR ', $parts).')';
        }
        if (!$rule instanceof Comparison) {
            throw new \LogicException(\sprintf('No SQL for a rule of class %s.', get_debug_type($rule)));
        }
        $type = $schema->typeOf($rule->subject);
        if (null === $type) {
            return 'FALSE';
        }
        if ($rule->subject->variable) {
            // The context, not the rows: answered here, the same for every row.
            return $this->evaluator->holds($rule, [], $schema, $variables) ? 'TRUE' : 'FALSE';
        }
        if (ValueType::List === $type) {
            throw new UnsupportedRule(\sprintf('The list field "%s" has no SQL of its own: evaluate the rule in PHP.', $rule->subject->name));
        }

        return $this->comparison($rule, $type, $columns->column($rule->subject->name), $variables, $prefix, $parameters, $types);
    }

    /**
     * @param array<string, mixed>  $parameters
     * @param array<string, string> $types
     */
    private function comparison(Comparison $comparison, ValueType $type, string $column, VariableValues $variables, string $prefix, array &$parameters, array &$types): string
    {
        $textual = \in_array($type, [ValueType::Text, ValueType::Choice, ValueType::Id], true);
        // An id column is a UUID or an integer: compared as text, as the evaluator does.
        $column = ValueType::Id === $type ? \sprintf('CAST(%s AS TEXT)', $column) : $column;
        $operator = $comparison->operator;
        if (Operator::Empty === $operator) {
            return $textual ? \sprintf("(%1\$s IS NULL OR CAST(%1\$s AS TEXT) = '')", $column) : $column.' IS NULL';
        }
        if (Operator::NotEmpty === $operator) {
            return $textual ? \sprintf("(%1\$s IS NOT NULL AND CAST(%1\$s AS TEXT) <> '')", $column) : $column.' IS NOT NULL';
        }
        $value = $comparison->value;
        if ($value instanceof Reference) {
            $value = $variables->get($value->name);
            if (null === $value) {
                return 'FALSE';
            }
            if (Operator::In === $operator && !\is_array($value)) {
                $value = [$value];
            }
        }
        $bind = function (mixed $raw) use ($type, $prefix, &$parameters, &$types): string {
            $name = $prefix.'_'.\count($parameters);
            $normalized = TypedValue::normalize($raw, $type);
            [$parameters[$name], $types[$name]] = match ($type) {
                ValueType::Boolean => [$normalized, 'boolean'],
                ValueType::DateTime => [$normalized instanceof \DateTimeInterface ? $normalized->format('Y-m-d\TH:i:s.uP') : $normalized, 'string'],
                default => [\is_float($normalized) ? self::number($normalized) : $normalized, 'string'],
            };
            $cast = self::CASTS[$type->value] ?? null;

            return null === $cast ? ':'.$name : \sprintf('CAST(:%s AS %s)', $name, $cast);
        };
        $like = function (string $pattern) use ($prefix, &$parameters, &$types): string {
            $name = $prefix.'_'.\count($parameters);
            $parameters[$name] = $pattern;
            $types[$name] = 'string';

            return ':'.$name;
        };
        // The text the LIKE operators look for, LIKE's own wildcards taken literally.
        $escaped = static fn (): string => addcslashes(TypedValue::asText(TypedValue::normalize($value, ValueType::Text)), '\\%_');
        $text = \sprintf('CAST(%s AS TEXT)', $column);

        return match ($operator) {
            Operator::Eq => \sprintf('COALESCE(%s = %s, FALSE)', $column, $bind($value)),
            Operator::Neq => \sprintf('(%1$s IS NULL OR %1$s <> %2$s)', $column, $bind($value)),
            Operator::Lt, Operator::Lte, Operator::Gt, Operator::Gte => \sprintf('COALESCE(%s %s %s, FALSE)', $column, self::COMPARE[$operator->value], $bind($value)),
            Operator::Contains => \sprintf("COALESCE(%s ILIKE %s ESCAPE '\\', FALSE)", $text, $like('%'.$escaped().'%')),
            Operator::NotContains => \sprintf("(%s IS NULL OR %s NOT ILIKE %s ESCAPE '\\')", $column, $text, $like('%'.$escaped().'%')),
            Operator::StartsWith => \sprintf("COALESCE(%s ILIKE %s ESCAPE '\\', FALSE)", $text, $like($escaped().'%')),
            Operator::EndsWith => \sprintf("COALESCE(%s ILIKE %s ESCAPE '\\', FALSE)", $text, $like('%'.$escaped())),
            Operator::In => \is_array($value) && [] !== $value
                ? \sprintf('COALESCE(%s IN (%s), FALSE)', $column, implode(', ', array_map($bind, array_values($value))))
                : 'FALSE',
            Operator::Between => \is_array($value) && 2 === \count($value)
                ? \sprintf('COALESCE(%s BETWEEN %s AND %s, FALSE)', $column, $bind(array_values($value)[0]), $bind(array_values($value)[1]))
                : 'FALSE',
        };
    }

    /**
     * A float as PostgreSQL's NUMERIC reads it, without PHP's exponent for large or tiny values.
     */
    private static function number(float $value): string
    {
        $text = rtrim(rtrim(\sprintf('%.14F', $value), '0'), '.');

        return '' === $text || '-0' === $text ? '0' : $text;
    }
}
