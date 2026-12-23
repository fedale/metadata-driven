<?php

declare(strict_types=1);

namespace App\Module\Access\Application;

use App\Module\Access\Contract\PrincipalRolesInterface;
use App\Module\Access\Contract\RoleAudience;
use Fedale\RbacBundle\Contract\AssignmentStorageInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Whoever acts now, as the security token has them: a member (their email, and the items
 * assigned to them), or another principal acting as roles (an API key: PrincipalRolesInterface).
 */
final class ActingPrincipal
{
    public function __construct(
        private readonly Security $security,
        private readonly AssignmentStorageInterface $assignments,
        /** @var iterable<PrincipalRolesInterface> */
        #[AutowireIterator(PrincipalRolesInterface::TAG)]
        private readonly iterable $principals = [],
    ) {
    }

    public function identifier(): ?string
    {
        return $this->security->getUser()?->getUserIdentifier();
    }

    /**
     * The items assigned to the principal (roles, a permission given directly), or the roles of
     * whoever else acts; none for no one.
     *
     * @return list<string>
     */
    public function assigned(): array
    {
        $identifier = $this->identifier();
        if (null === $identifier) {
            return [];
        }
        foreach ($this->principals as $principals) {
            $roles = $principals->rolesOf($identifier);
            if (null !== $roles) {
                return $roles;
            }
        }

        return array_values($this->assignments->getAssignments($identifier));
    }

    /**
     * A member signed in, not another principal acting as roles, nor a portal user.
     */
    public function isMember(): bool
    {
        $identifier = $this->identifier();
        if (null === $identifier || RoleAudience::Portal === RoleAudience::of($identifier)) {
            return false;
        }
        foreach ($this->principals as $principals) {
            if (null !== $principals->rolesOf($identifier)) {
                return false;
            }
        }

        return true;
    }
}
