<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula;

use App\Module\FieldType\Domain\Formula\Node\Binary;
use App\Module\FieldType\Domain\Formula\Node\Call;
use App\Module\FieldType\Domain\Formula\Node\FieldRef;
use App\Module\FieldType\Domain\Formula\Node\Literal;
use App\Module\FieldType\Domain\Formula\Node\Node;
use App\Module\FieldType\Domain\Formula\Node\Unary;

/**
 * A type-checked formula as a PostgreSQL expression of a generated column
 * (`GENERATED ALWAYS AS (…) STORED`, docs/internal/computed-fields-plan.md, decision 1): built
 * from immutable functions only, the only ones such a column accepts.
 *
 * Nothing typed by a user reaches the SQL as such: a field is its quoted column, a number its
 * digits (the parser reads only digits and a point), a text a literal with its quotes doubled
 * (standard strings: a backslash is a backslash). A division by zero gives null (decision 8). A
 * text joined with & reads null as empty; a moment reads as its date in UTC.
 *
 * Each node is compiled once, and its type worked out once (TypeChecker's memo): the work, and the
 * SQL, grow with the size of the formula, never faster.
 */
final class SqlCompiler
{
    private readonly TypeChecker $types;

    /**
     * @param array<string, FormulaColumn> $columns the fields a formula may read, by name
     */
    public function __construct(
        private readonly array $columns,
        string $source,
    ) {
        $this->types = new TypeChecker(array_map(static fn (FormulaColumn $column): FormulaType => $column->type, $columns), $source);
    }

    /**
     * @throws FormulaError the formula's types do not fit
     */
    public function compile(Node $node): string
    {
        $this->types->type($node);

        return $this->sql($node);
    }

    private function sql(Node $node): string
    {
        return match (true) {
            $node instanceof Literal => self::literal($node),
            $node instanceof FieldRef => $this->field($node),
            $node instanceof Unary => '-' === $node->operator ? '(-'.$this->sql($node->operand).')' : '(NOT '.$this->sql($node->operand).')',
            $node instanceof Binary => $this->binary($node),
            $node instanceof Call => $this->call($node),
            default => throw new \LogicException(\sprintf('No SQL for %s.', get_debug_type($node))),
        };
    }

    private static function literal(Literal $node): string
    {
        return match ($node->type) {
            FormulaType::Number => 'CAST('.self::digits($node->value).' AS numeric)',
            FormulaType::Text => self::text(\is_string($node->value) ? $node->value : ''),
            FormulaType::Boolean => true === $node->value ? 'TRUE' : 'FALSE',
            default => 'NULL',
        };
    }

    private function field(FieldRef $node): string
    {
        $column = $this->columns[$node->name];
        if ($column->moment) {
            // timezone(text, timestamptz) with a constant zone is immutable; the session's is not.
            return '(('.$column->sql." AT TIME ZONE 'UTC')::date)";
        }

        return FormulaType::Number === $column->type ? 'CAST('.$column->sql.' AS numeric)' : $column->sql;
    }

    private function binary(Binary $node): string
    {
        $left = $this->sql($node->left);
        $right = $this->sql($node->right);

        return match ($node->operator) {
            '/' => \sprintf('(%s / NULLIF(%s, 0))', $left, $right),
            '%' => \sprintf('MOD(%s, NULLIF(%s, 0))', $left, $right),
            '&' => \sprintf("(COALESCE(%s, '') || COALESCE(%s, ''))", $left, $right),
            'and' => \sprintf('(%s AND %s)', $left, $right),
            'or' => \sprintf('(%s OR %s)', $left, $right),
            '+', '-', '*', '=', '<>', '<', '<=', '>', '>=' => \sprintf('(%s %s %s)', $left, $node->operator, $right),
            default => throw new \LogicException(\sprintf('No operator "%s".', $node->operator)),
        };
    }

    private function call(Call $node): string
    {
        $arguments = $node->arguments;
        $sql = array_map($this->sql(...), $arguments);
        $list = implode(', ', $sql);

        return match ($node->name) {
            'if' => \sprintf('(CASE WHEN %s THEN %s ELSE %s END)', $this->condition($arguments[0], $sql[0]), $sql[1], $sql[2]),
            'coalesce' => \sprintf('COALESCE(%s)', $list),
            'round' => isset($sql[1]) ? \sprintf('ROUND(%s, CAST(%s AS integer))', $sql[0], $sql[1]) : \sprintf('ROUND(%s)', $sql[0]),
            'floor', 'ceil', 'abs', 'upper', 'lower', 'trim' => \sprintf('%s(%s)', strtoupper($node->name), $sql[0]),
            // LEAST and GREATEST leave the nulls out, as a spreadsheet's MIN and MAX.
            'min' => \sprintf('LEAST(%s)', $list),
            'max' => \sprintf('GREATEST(%s)', $list),
            'length' => \sprintf('CAST(CHAR_LENGTH(%s) AS numeric)', $sql[0]),
            'left', 'right' => \sprintf('%s(%s, CAST(%s AS integer))', strtoupper($node->name), $sql[0], $sql[1]),
            'year', 'month', 'day' => \sprintf('EXTRACT(%s FROM %s)', strtoupper($node->name), $sql[0]),
            'days_between' => \sprintf('CAST((%s - %s) AS numeric)', $sql[1], $sql[0]),
            'add_days' => \sprintf('(%s + CAST(%s AS integer))', $sql[0], $sql[1]),
            'text' => $this->asText($arguments[0], $sql[0]),
            'is_empty' => \sprintf('(NOT %s)', $this->condition($arguments[0], $sql[0])),
            default => throw new \LogicException(\sprintf('No function "%s".', $node->name)),
        };
    }

    /**
     * A value as a condition: true or false as it is; any other value, whether it has one (a text,
     * whether it is not empty). $sql is the node's, compiled once by the caller: compiling it
     * again would double the work at every nested condition.
     */
    private function condition(Node $node, string $sql): string
    {
        return match ($this->types->type($node)) {
            FormulaType::Boolean => 'COALESCE('.$sql.', FALSE)',
            FormulaType::Text => \sprintf("(NULLIF(%s, '') IS NOT NULL)", $sql),
            default => '('.$sql.' IS NOT NULL)',
        };
    }

    /**
     * A value as a text, by immutable functions only: a date as 2024-03-12 whatever the session's
     * DateStyle (to_char and date::text are not immutable), a number with its digits.
     */
    private function asText(Node $node, string $sql): string
    {
        return match ($this->types->type($node)) {
            FormulaType::Date => \sprintf(
                "(CAST(CAST(EXTRACT(YEAR FROM %1\$s) AS integer) AS text) || '-' || LPAD(CAST(CAST(EXTRACT(MONTH FROM %1\$s) AS integer) AS text), 2, '0') || '-' || LPAD(CAST(CAST(EXTRACT(DAY FROM %1\$s) AS integer) AS text), 2, '0'))",
                $sql,
            ),
            FormulaType::Text => $sql,
            default => \sprintf('CAST(%s AS text)', $sql),
        };
    }

    private static function digits(string|bool|null $value): string
    {
        return \is_string($value) && 1 === preg_match('/^\d+(\.\d+)?$/', $value) ? $value : throw new \LogicException('A number literal holds digits only.');
    }

    /** A text literal: its quotes doubled; a NUL byte, which PostgreSQL refuses, left out. */
    private static function text(string $value): string
    {
        return "'".str_replace(["\0", "'"], ['', "''"], $value)."'";
    }
}
