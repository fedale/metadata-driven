<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A subject compared with a value: `status in [open, review]`, `owner eq $CURRENT_USER`,
 * `$CURRENT_USER.roles contains ROLE_SALES`.
 *
 * The subject is a field of the record or a variable. A comparison on a variable tests the
 * context, not the record: it holds for every record or for none. The value is a literal (a
 * scalar; a list for "in"; the lowest and the highest for "between"), a variable, or nothing for
 * the operators taking none.
 */
final readonly class Comparison implements Rule
{
    /**
     * @param mixed $value a scalar, a list of scalars, a Reference or null once valid; anything
     *                     RuleJson read until the validator has seen it
     */
    public function __construct(
        public Reference $subject,
        public Operator $operator,
        public mixed $value = null,
    ) {
    }
}
