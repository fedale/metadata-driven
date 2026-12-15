<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * Some variables rules may name, and their values now: the clock's (NOW, TODAY), the current
 * user's (another module's). Implementations carry the tag TAG; RuleVariablesInterface gathers
 * them all.
 */
interface VariableProviderInterface
{
    public const string TAG = 'app.rule_variables';

    /**
     * @return list<VariableDefinition>
     */
    public function variables(): array;

    /**
     * The value of one of its variables now: a scalar, a list of scalars, a DateTimeInterface, or
     * null when it has none (no user signed in).
     */
    public function value(string $name): mixed;
}
