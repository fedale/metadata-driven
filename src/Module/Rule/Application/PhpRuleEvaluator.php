<?php

declare(strict_types=1);

namespace App\Module\Rule\Application;

use App\Module\Rule\Contract\Comparison;
use App\Module\Rule\Contract\Connector;
use App\Module\Rule\Contract\Group;
use App\Module\Rule\Contract\Operator;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\Rule;
use App\Module\Rule\Contract\RuleEvaluatorInterface;
use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableValues;
use App\Module\Rule\Domain\TypedValue;

/**
 * The rule in PHP. Every answer here has its twin in SqlRuleCompiler: change one, change both
 * (RuleEvaluatorsAgreeTest runs both on the same rows).
 */
final class PhpRuleEvaluator implements RuleEvaluatorInterface
{
    public function holds(Rule $rule, array $record, RuleSchema $schema, VariableValues $variables): bool
    {
        if ($rule instanceof Group) {
            foreach ($rule->rules as $nested) {
                $holds = $this->holds($nested, $record, $schema, $variables);
                if ($holds === (Connector::Any === $rule->connector)) {
                    return $holds;
                }
            }

            // All held, or none did.
            return Connector::All === $rule->connector;
        }
        if (!$rule instanceof Comparison) {
            throw new \LogicException(\sprintf('No evaluation for a rule of class %s.', get_debug_type($rule)));
        }

        return $this->comparison($rule, $record, $schema, $variables);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function comparison(Comparison $comparison, array $record, RuleSchema $schema, VariableValues $variables): bool
    {
        $type = $schema->typeOf($comparison->subject);
        if (null === $type) {
            // Not valid: nothing passes it.
            return false;
        }
        $operator = $comparison->operator;
        $subject = $comparison->subject->variable ? $variables->get($comparison->subject->name) : ($record[$comparison->subject->name] ?? null);
        $subject = self::normalized($subject, $type);
        if ($comparison->subject->variable && null === $subject) {
            // A variable without a value fails, but for asking whether it has one.
            return Operator::Empty === $operator;
        }
        if (Operator::Empty === $operator || Operator::NotEmpty === $operator) {
            return TypedValue::isEmpty($subject) === (Operator::Empty === $operator);
        }
        $value = $comparison->value;
        if ($value instanceof Reference) {
            $value = $variables->get($value->name);
            if (null === $value) {
                return false;
            }
            // A list variable as the value of "in": its items.
            if (Operator::In === $operator && !\is_array($value)) {
                $value = [$value];
            }
        }
        if (null === $subject) {
            return $operator->holdsForNull();
        }
        $itemType = ValueType::List === $type ? ValueType::Text : $type;

        return match ($operator) {
            Operator::Eq => self::equals($subject, $value, $type),
            Operator::Neq => !self::equals($subject, $value, $type),
            Operator::Lt => TypedValue::compare($subject, TypedValue::normalize($value, $type), $type) < 0,
            Operator::Lte => TypedValue::compare($subject, TypedValue::normalize($value, $type), $type) <= 0,
            Operator::Gt => TypedValue::compare($subject, TypedValue::normalize($value, $type), $type) > 0,
            Operator::Gte => TypedValue::compare($subject, TypedValue::normalize($value, $type), $type) >= 0,
            Operator::Contains => self::contains($subject, TypedValue::normalize($value, $itemType), $type),
            Operator::NotContains => !self::contains($subject, TypedValue::normalize($value, $itemType), $type),
            Operator::StartsWith => str_starts_with(mb_strtolower(TypedValue::asText($subject)), mb_strtolower(TypedValue::asText(TypedValue::normalize($value, $type)))),
            Operator::EndsWith => str_ends_with(mb_strtolower(TypedValue::asText($subject)), mb_strtolower(TypedValue::asText(TypedValue::normalize($value, $type)))),
            Operator::In => \is_array($value) && [] !== array_filter($value, static fn (mixed $item): bool => self::equals($subject, $item, $type)),
            Operator::Between => \is_array($value) && 2 === \count($value)
                && TypedValue::compare($subject, TypedValue::normalize(array_values($value)[0], $type), $type) >= 0
                && TypedValue::compare($subject, TypedValue::normalize(array_values($value)[1], $type), $type) <= 0,
        };
    }

    /**
     * A stored value that is none of its type (a column changed under it) counts as missing.
     */
    private static function normalized(mixed $value, ValueType $type): mixed
    {
        try {
            return TypedValue::normalize($value, $type);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    private static function equals(mixed $subject, mixed $value, ValueType $type): bool
    {
        return 0 === TypedValue::compare($subject, TypedValue::normalize($value, $type), $type);
    }

    private static function contains(mixed $subject, mixed $value, ValueType $type): bool
    {
        if (ValueType::List === $type) {
            return \is_array($subject) && \in_array($value, $subject, true);
        }

        return str_contains(mb_strtolower(TypedValue::asText($subject)), mb_strtolower(TypedValue::asText($value)));
    }
}
