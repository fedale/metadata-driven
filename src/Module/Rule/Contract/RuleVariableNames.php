<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A rule with one of its variables renamed, wherever it appears: as a comparison's subject or as
 * its value (a list of values holds literals only). What a consumer storing rules needs when a provider's
 * variable changes name (a portal object renamed changes its $MY_RECORD.<object>). Fields are
 * left alone: RuleFields renames those.
 */
final class RuleVariableNames
{
    public static function rename(Rule $rule, string $from, string $to): Rule
    {
        if ($rule instanceof Group) {
            return new Group($rule->connector, array_map(static fn (Rule $nested): Rule => self::rename($nested, $from, $to), $rule->rules));
        }
        if (!$rule instanceof Comparison) {
            return $rule;
        }

        return new Comparison(self::reference($rule->subject, $from, $to), $rule->operator, self::value($rule->value, $from, $to));
    }

    /**
     * A value that may be a reference to the variable: a comparison's, a preset's.
     */
    public static function value(mixed $value, string $from, string $to): mixed
    {
        return $value instanceof Reference ? self::reference($value, $from, $to) : $value;
    }

    private static function reference(Reference $reference, string $from, string $to): Reference
    {
        return $reference->variable && $from === $reference->name ? Reference::variable($to) : $reference;
    }
}
