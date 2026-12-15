<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A rule that can't be read (RuleJson) or doesn't fit its schema (RuleValidatorInterface).
 */
final class InvalidRule extends \InvalidArgumentException
{
    /**
     * @param non-empty-list<RuleProblem> $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', array_map(
            static fn (RuleProblem $problem): string => ('' === $problem->path ? '' : $problem->path.': ').$problem->message,
            $problems,
        )));
    }
}
