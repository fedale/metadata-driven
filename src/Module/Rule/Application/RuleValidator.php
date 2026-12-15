<?php

declare(strict_types=1);

namespace App\Module\Rule\Application;

use App\Module\Rule\Contract\Comparison;
use App\Module\Rule\Contract\Group;
use App\Module\Rule\Contract\InvalidRule;
use App\Module\Rule\Contract\Operator;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\Rule;
use App\Module\Rule\Contract\RuleProblem;
use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\Contract\RuleValidatorInterface;
use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Domain\TypedValue;
use App\Shared\Message\Message;

final class RuleValidator implements RuleValidatorInterface
{
    public function problems(Rule $rule, RuleSchema $schema): array
    {
        return $this->check($rule, $schema, '', 0);
    }

    public function assertValid(Rule $rule, RuleSchema $schema): void
    {
        $problems = $this->problems($rule, $schema);
        if ([] !== $problems) {
            throw new InvalidRule($problems);
        }
    }

    /**
     * @return list<RuleProblem>
     */
    private function check(Rule $rule, RuleSchema $schema, string $path, int $depth): array
    {
        if ($rule instanceof Group) {
            if ($depth >= self::MAX_DEPTH) {
                return [new RuleProblem($path, new Message('rule.too_deep', 'Groups nest at most %depth% deep.', ['depth' => self::MAX_DEPTH]))];
            }
            $problems = [];
            foreach ($rule->rules as $i => $nested) {
                $problems = [...$problems, ...$this->check($nested, $schema, ('' === $path ? '' : $path.'.').$i, $depth + 1)];
            }

            return $problems;
        }
        if (!$rule instanceof Comparison) {
            throw new \LogicException(\sprintf('No validation for a rule of class %s.', get_debug_type($rule)));
        }
        $problem = $this->comparison($rule, $schema);

        return null === $problem ? [] : [new RuleProblem($path, $problem)];
    }

    private function comparison(Comparison $comparison, RuleSchema $schema): ?Message
    {
        $subject = $comparison->subject;
        $type = $schema->typeOf($subject);
        if (null === $type) {
            return $subject->variable
                ? new Message('rule.unknown_variable', 'There is no variable "%variable%".', ['variable' => $subject->name])
                : new Message('rule.unknown_field', 'There is no field "%field%".', ['field' => $subject->name]);
        }
        $operator = $comparison->operator;
        if (!\in_array($operator, $type->operators(), true)) {
            return new Message('rule.operator_not_allowed', 'The operator "%operator%" does not apply to "%subject%".', ['operator' => $operator->value, 'subject' => $subject->name]);
        }
        $value = $comparison->value;
        if ($operator->isUnary()) {
            return null === $value ? null : new Message('rule.no_value', 'The operator "%operator%" takes no value.', ['operator' => $operator->value]);
        }
        if ($value instanceof Reference) {
            return $this->variableValue($subject, $type, $operator, $value, $schema);
        }

        return match ($operator) {
            Operator::In => \is_array($value) && [] !== $value && $this->allOf($value, $type)
                ? null
                : new Message('rule.value_list', 'The operator "in" on "%subject%" takes a list of values of its type.', ['subject' => $subject->name]),
            Operator::Between => \is_array($value) && 2 === \count($value) && $this->allOf($value, $type)
                ? null
                : new Message('rule.value_pair', 'The operator "between" on "%subject%" takes two values of its type: the lowest and the highest.', ['subject' => $subject->name]),
            default => $this->single($value, $type, $operator, $subject),
        };
    }

    private function single(mixed $value, ValueType $type, Operator $operator, Reference $subject): ?Message
    {
        // A list's contains takes one of its items: a text.
        $itemType = ValueType::List === $type ? ValueType::Text : $type;
        if (null === $value || \is_array($value) || !$this->allOf([$value], $itemType)) {
            return new Message('rule.value_invalid', 'The value given to "%subject%" does not fit its type.', ['subject' => $subject->name]);
        }
        $matchesText = \in_array($operator, [Operator::Contains, Operator::NotContains, Operator::StartsWith, Operator::EndsWith], true);
        if ($matchesText && '' === $value) {
            return new Message('rule.value_missing', 'The operator "%operator%" on "%subject%" takes a value.', ['operator' => $operator->value, 'subject' => $subject->name]);
        }

        return null;
    }

    private function variableValue(Reference $subject, ValueType $type, Operator $operator, Reference $variable, RuleSchema $schema): ?Message
    {
        $variableType = $schema->typeOf(Reference::variable($variable->name));
        if (null === $variableType) {
            return new Message('rule.unknown_variable', 'There is no variable "%variable%".', ['variable' => $variable->name]);
        }
        $fits = match (true) {
            // Two values: no variable holds both.
            Operator::Between === $operator => false,
            // In a list variable's items, or equal to a single one.
            Operator::In === $operator => ValueType::List === $variableType || $type->accepts($variableType),
            // A list's contains takes a text.
            ValueType::List === $type => ValueType::Text->accepts($variableType),
            default => $type->accepts($variableType),
        };

        return $fits ? null : new Message('rule.variable_incompatible', 'The variable "%variable%" does not fit "%subject%".', ['variable' => $variable->name, 'subject' => $subject->name]);
    }

    /**
     * @param array<mixed> $values
     */
    private function allOf(array $values, ValueType $type): bool
    {
        foreach ($values as $value) {
            if (null === $value || \is_array($value)) {
                return false;
            }
            try {
                TypedValue::normalize($value, $type);
            } catch (\UnexpectedValueException) {
                return false;
            }
        }

        return true;
    }
}
