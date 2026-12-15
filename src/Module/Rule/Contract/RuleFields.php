<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * The fields a rule names, and the rule with one of them renamed: what a consumer storing rules
 * needs when a field of its schema is renamed or removed. A removed field is left in the rule,
 * which no longer fits its schema then: the validator says so, and the rule is never quietly
 * widened by dropping the condition.
 */
final class RuleFields
{
    /**
     * @return list<string> each name once, in the order of the rule
     */
    public static function names(Rule $rule): array
    {
        if ($rule instanceof Group) {
            return array_values(array_unique(array_merge([], ...array_map(self::names(...), $rule->rules))));
        }

        return $rule instanceof Comparison && !$rule->subject->variable ? [$rule->subject->name] : [];
    }

    public static function rename(Rule $rule, string $from, string $to): Rule
    {
        if ($rule instanceof Group) {
            return new Group($rule->connector, array_map(static fn (Rule $nested): Rule => self::rename($nested, $from, $to), $rule->rules));
        }
        if ($rule instanceof Comparison && !$rule->subject->variable && $from === $rule->subject->name) {
            return new Comparison(Reference::field($to), $rule->operator, $rule->value);
        }

        return $rule;
    }
}
