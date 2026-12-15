<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A rule as a sentence in the user's language ("Status is one of Open, Review, or Created by is
 * the current user"), with the labels of the schema.
 */
interface RuleDescriberInterface
{
    public function describe(Rule $rule, RuleSchema $schema): string;
}
