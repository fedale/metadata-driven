<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula;

use App\Module\FieldType\Domain\Formula\Node\Binary;
use App\Module\FieldType\Domain\Formula\Node\Call;
use App\Module\FieldType\Domain\Formula\Node\FieldRef;
use App\Module\FieldType\Domain\Formula\Node\Literal;
use App\Module\FieldType\Domain\Formula\Node\Node;
use App\Module\FieldType\Domain\Formula\Node\Unary;
use App\Shared\Message\Message;

/**
 * The type of a formula, and of each of its parts, against the fields it may read; refuses what
 * does not fit (a text added to a number, an unknown field or function, a wrong number of
 * arguments), saying where.
 *
 * The functions (docs/internal/computed-fields-plan.md): if, coalesce, round, floor, ceil, abs,
 * min, max, upper, lower, trim, length, left, right, year, month, day, days_between, add_days,
 * text, is_empty.
 */
final class TypeChecker
{
    /** Each function's arguments: [least, most (null: no limit)]. */
    public const array FUNCTIONS = [
        'if' => [3, 3], 'coalesce' => [1, null], 'round' => [1, 2], 'floor' => [1, 1], 'ceil' => [1, 1],
        'abs' => [1, 1], 'min' => [1, null], 'max' => [1, null], 'upper' => [1, 1], 'lower' => [1, 1],
        'trim' => [1, 1], 'length' => [1, 1], 'left' => [2, 2], 'right' => [2, 2], 'year' => [1, 1],
        'month' => [1, 1], 'day' => [1, 1], 'days_between' => [2, 2], 'add_days' => [2, 2],
        'text' => [1, 1], 'is_empty' => [1, 1],
    ];

    /**
     * Each node's type, worked out once: asked again for a part of the tree (by the SQL compiler),
     * it is not checked again, so the work stays linear in the size of the formula.
     *
     * @var \SplObjectStorage<Node, FormulaType>
     */
    private \SplObjectStorage $types;

    /**
     * @param array<string, FormulaType> $fields the fields a formula may read, by name
     * @param string                     $source the formula's text, for where an error is
     */
    public function __construct(
        private readonly array $fields,
        private readonly string $source,
    ) {
        $this->types = new \SplObjectStorage();
    }

    /**
     * @throws FormulaError
     */
    public function type(Node $node): FormulaType
    {
        if (!$this->types->offsetExists($node)) {
            $this->types->offsetSet($node, $this->check($node));
        }

        return $this->types->offsetGet($node);
    }

    private function check(Node $node): FormulaType
    {
        return match (true) {
            $node instanceof Literal => $node->type,
            $node instanceof FieldRef => $this->fields[$node->name] ?? throw $this->error($node, static fn (string $at): Message => new Message('formula.unknown_field', 'Unknown field "%name%" at %at%.', ['name' => $node->name, 'at' => $at])),
            $node instanceof Unary => $this->unary($node),
            $node instanceof Binary => $this->binary($node),
            $node instanceof Call => $this->call($node),
            default => throw new \LogicException(\sprintf('No type for %s.', get_debug_type($node))),
        };
    }

    /**
     * The names of the fields a formula reads.
     *
     * @return list<string>
     */
    public static function fieldsOf(Node $node): array
    {
        $names = match (true) {
            $node instanceof FieldRef => [$node->name],
            $node instanceof Unary => self::fieldsOf($node->operand),
            $node instanceof Binary => [...self::fieldsOf($node->left), ...self::fieldsOf($node->right)],
            $node instanceof Call => array_merge([], ...array_map(self::fieldsOf(...), $node->arguments)),
            default => [],
        };

        return array_values(array_unique($names));
    }

    private function unary(Unary $node): FormulaType
    {
        $expected = '-' === $node->operator ? FormulaType::Number : FormulaType::Boolean;
        $this->expectOperand($node->operator, $node->operand, $expected);

        return $expected;
    }

    private function binary(Binary $node): FormulaType
    {
        switch ($node->operator) {
            case '+': case '-': case '*': case '/': case '%':
                $this->expectOperand($node->operator, $node->left, FormulaType::Number);
                $this->expectOperand($node->operator, $node->right, FormulaType::Number);

                return FormulaType::Number;
            case '&':
                $this->expectOperand('&', $node->left, FormulaType::Text);
                $this->expectOperand('&', $node->right, FormulaType::Text);

                return FormulaType::Text;
            case 'and': case 'or':
                $this->expectOperand($node->operator, $node->left, FormulaType::Boolean);
                $this->expectOperand($node->operator, $node->right, FormulaType::Boolean);

                return FormulaType::Boolean;
        }

        // A comparison: two values of one type; true or false compare for (in)equality only.
        $left = $this->type($node->left);
        $right = $this->type($node->right);
        if (FormulaType::Null === $left || FormulaType::Null === $right) {
            throw $this->error($node, static fn (string $at): Message => new Message('formula.compare_null', 'Compare with null through is_empty() at %at%.', ['at' => $at]));
        }
        $this->expectSame($node, $left, $right);
        if (FormulaType::Boolean === $left && !\in_array($node->operator, ['=', '<>'], true)) {
            throw $this->operandError($node->operator, $node->left, self::comparable(), $left);
        }

        return FormulaType::Boolean;
    }

    private function call(Call $node): FormulaType
    {
        $name = $node->name;
        [$least, $most] = self::FUNCTIONS[$name] ?? throw $this->error($node, static fn (string $at): Message => new Message('formula.unknown_function', 'Unknown function "%name%" at %at%.', ['name' => $name, 'at' => $at]));
        $count = \count($node->arguments);
        if ($count < $least || (null !== $most && $count > $most)) {
            throw $this->error($node, match (true) {
                $least === $most => static fn (string $at): Message => new Message('formula.arguments_exactly', '%name%() takes %count% value(s) at %at%.', ['name' => $name, 'count' => $least, 'at' => $at]), null === $most => static fn (string $at): Message => new Message('formula.arguments_at_least', '%name%() takes at least %count% value(s) at %at%.', ['name' => $name, 'count' => $least, 'at' => $at]), default => static fn (string $at): Message => new Message('formula.arguments_between', '%name%() takes %least% to %most% values at %at%.', ['name' => $name, 'least' => $least, 'most' => $most, 'at' => $at]),
            });
        }
        $arguments = $node->arguments;

        switch ($name) {
            case 'if':
                // The condition may be true or false, or any value: whether it has one.
                $this->type($arguments[0]);

                return $this->common($node, [$arguments[1], $arguments[2]]);
            case 'coalesce':
                return $this->common($node, $arguments);
            case 'min': case 'max':
                $type = $this->common($node, $arguments);
                if (FormulaType::Boolean === $type) {
                    throw $this->argumentError($name, $arguments[0], self::comparable(), $type);
                }

                return $type;
            case 'round': case 'floor': case 'ceil': case 'abs':
                $this->expectArguments($name, $arguments, FormulaType::Number);

                return FormulaType::Number;
            case 'upper': case 'lower': case 'trim':
                $this->expectArguments($name, $arguments, FormulaType::Text);

                return FormulaType::Text;
            case 'length':
                $this->expectArguments($name, $arguments, FormulaType::Text);

                return FormulaType::Number;
            case 'left': case 'right':
                $this->expectArguments($name, $arguments, FormulaType::Text, FormulaType::Number);

                return FormulaType::Text;
            case 'year': case 'month': case 'day':
                $this->expectArguments($name, $arguments, FormulaType::Date);

                return FormulaType::Number;
            case 'days_between':
                $this->expectArguments($name, $arguments, FormulaType::Date, FormulaType::Date);

                return FormulaType::Number;
            case 'add_days':
                $this->expectArguments($name, $arguments, FormulaType::Date, FormulaType::Number);

                return FormulaType::Date;
            case 'text':
                $this->type($arguments[0]);

                return FormulaType::Text;
            default: // is_empty
                $this->type($arguments[0]);

                return FormulaType::Boolean;
        }
    }

    /**
     * The one type several values share (null fits any); null when they are all null.
     *
     * @param list<Node> $values
     */
    private function common(Call $node, array $values): FormulaType
    {
        $common = FormulaType::Null;
        foreach ($values as $value) {
            $type = $this->type($value);
            $this->expectSame($value, $common, $type);
            if (FormulaType::Null !== $type) {
                $common = $type;
            }
        }

        return $common;
    }

    /**
     * @param list<Node> $arguments
     */
    private function expectArguments(string $name, array $arguments, FormulaType ...$expected): void
    {
        foreach ($arguments as $i => $argument) {
            $wanted = $expected[$i] ?? $expected[array_key_last($expected)];
            $type = $this->type($argument);
            if (!$type->fits($wanted)) {
                throw $this->argumentError($name, $argument, self::typeName($wanted), $type);
            }
        }
    }

    private function expectOperand(string $operator, Node $operand, FormulaType $expected): void
    {
        $type = $this->type($operand);
        if (!$type->fits($expected)) {
            throw $this->operandError($operator, $operand, self::typeName($expected), $type);
        }
    }

    private function expectSame(Node $node, FormulaType $left, FormulaType $right): void
    {
        if (!$left->fits($right)) {
            throw $this->error($node, static fn (string $at): Message => new Message('formula.mismatch', 'These values are of two types, %left% and %right%, at %at%.', ['left' => self::typeName($left), 'right' => self::typeName($right), 'at' => $at]));
        }
    }

    private function operandError(string $operator, Node $operand, Message $expected, FormulaType $actual): FormulaError
    {
        return $this->error($operand, static fn (string $at): Message => new Message('formula.operand', '"%operator%" needs %expected%, not %actual%, at %at%.', ['operator' => $operator, 'expected' => $expected, 'actual' => self::typeName($actual), 'at' => $at]));
    }

    private function argumentError(string $name, Node $argument, Message $expected, FormulaType $actual): FormulaError
    {
        return $this->error($argument, static fn (string $at): Message => new Message('formula.argument', '%name%() needs %expected%, not %actual%, at %at%.', ['name' => $name, 'expected' => $expected, 'actual' => self::typeName($actual), 'at' => $at]));
    }

    public static function typeName(FormulaType $type): Message
    {
        return match ($type) {
            FormulaType::Number => new Message('formula.type.number', 'a number'),
            FormulaType::Text => new Message('formula.type.text', 'a text'),
            FormulaType::Boolean => new Message('formula.type.boolean', 'true or false'),
            FormulaType::Date => new Message('formula.type.date', 'a date'),
            FormulaType::Null => new Message('formula.type.null', 'null'),
        };
    }

    private static function comparable(): Message
    {
        return new Message('formula.type.comparable', 'a number, a text or a date');
    }

    /**
     * @param \Closure(string): Message $message
     */
    private function error(Node $node, \Closure $message): FormulaError
    {
        return FormulaError::at($this->source, $node->offset(), $message);
    }
}
