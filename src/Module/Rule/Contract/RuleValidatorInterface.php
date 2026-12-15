<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * Whether a rule fits a schema: every field and variable known, every operator one of its
 * subject's type, every value of the right shape and type, groups not nested too deep.
 */
interface RuleValidatorInterface
{
    /** Groups within groups, at most: deeper is no rule a person reads. */
    public const int MAX_DEPTH = 5;

    /**
     * @return list<RuleProblem> empty when it fits
     */
    public function problems(Rule $rule, RuleSchema $schema): array;

    /**
     * @throws InvalidRule
     */
    public function assertValid(Rule $rule, RuleSchema $schema): void;
}
