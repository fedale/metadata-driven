<?php

declare(strict_types=1);

namespace App\Module\Access\Application;

use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableDefinition;
use App\Module\Rule\Contract\VariableProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The rules' $CURRENT_USER.roles: the roles of the member signed in, those assigned and those
 * they contain, down the hierarchy. "The user is in this group" is a role (the plan's decision
 * 10): `CURRENT_USER.roles contains ROLE_SALES`.
 *
 * Only a member has them: an API key acts as roles too (PrincipalRolesInterface), but it is no
 * user, and a rule about the user fails for it as $CURRENT_USER does (CurrentUserVariables).
 */
#[AutoconfigureTag(VariableProviderInterface::TAG)]
final class CurrentRolesVariables implements VariableProviderInterface
{
    public function __construct(
        private readonly ActingPrincipal $principal,
        private readonly RoleHierarchy $hierarchy,
    ) {
    }

    public function variables(): array
    {
        return [new VariableDefinition('CURRENT_USER.roles', 'rule.variable.current_user_roles', ValueType::List)];
    }

    public function value(string $name): mixed
    {
        if ('CURRENT_USER.roles' !== $name || !$this->principal->isMember()) {
            return null;
        }

        return $this->hierarchy->expand($this->principal->assigned());
    }
}
