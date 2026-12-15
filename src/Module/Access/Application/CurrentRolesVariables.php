<?php

declare(strict_types=1);

namespace App\Module\Access\Application;

use App\Module\Access\Contract\PrincipalRolesInterface;
use App\Module\Rule\Contract\ValueType;
use App\Module\Rule\Contract\VariableDefinition;
use App\Module\Rule\Contract\VariableProviderInterface;
use Fedale\RbacBundle\Contract\AssignmentStorageInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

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
        private readonly Security $security,
        private readonly AssignmentStorageInterface $assignments,
        private readonly RoleHierarchy $hierarchy,
        /** @var iterable<PrincipalRolesInterface> */
        #[AutowireIterator(PrincipalRolesInterface::TAG)]
        private readonly iterable $principals = [],
    ) {
    }

    public function variables(): array
    {
        return [new VariableDefinition('CURRENT_USER.roles', 'rule.variable.current_user_roles', ValueType::List)];
    }

    public function value(string $name): mixed
    {
        $identifier = $this->security->getUser()?->getUserIdentifier();
        if ('CURRENT_USER.roles' !== $name || null === $identifier) {
            return null;
        }
        foreach ($this->principals as $principals) {
            if (null !== $principals->rolesOf($identifier)) {
                return null;
            }
        }

        return $this->hierarchy->expand($this->assignments->getAssignments($identifier));
    }
}
