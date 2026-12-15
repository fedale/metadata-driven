<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * The operators of a comparison: those of the grid's filters and of the workflows' conditions,
 * under the same names. Which ones apply depends on the subject's type (ValueType::operators()).
 */
enum Operator: string
{
    case Eq = 'eq';
    case Neq = 'neq';
    case Lt = 'lt';
    case Lte = 'lte';
    case Gt = 'gt';
    case Gte = 'gte';
    case Contains = 'contains';
    case NotContains = 'not_contains';
    case StartsWith = 'starts_with';
    case EndsWith = 'ends_with';
    case In = 'in';
    case Between = 'between';
    case Empty = 'empty';
    case NotEmpty = 'not_empty';

    /** Takes no value. */
    public function isUnary(): bool
    {
        return self::Empty === $this || self::NotEmpty === $this;
    }

    /**
     * Whether it holds for a missing value (null): only the negative ones, as `neq` in SQL is
     * written `(column <> value OR column IS NULL)`. Both evaluators answer from here.
     */
    public function holdsForNull(): bool
    {
        return self::Neq === $this || self::NotContains === $this || self::Empty === $this;
    }
}
