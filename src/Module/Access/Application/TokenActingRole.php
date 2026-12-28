<?php

declare(strict_types=1);

namespace App\Module\Access\Application;

use App\Module\Access\Contract\ActingRoleInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Puts a token of the role in the token storage for the work's duration: the RBAC checks
 * (fedale/rbac-bundle's AccessManager) start from the token's roles, so they answer as for a member
 * holding that role, through the roles it contains.
 */
final readonly class TokenActingRole implements ActingRoleInterface
{
    /** No email: no member's assignments are read for it. */
    private const string IDENTIFIER = 'acting-role';
    /** What every member's token has beside their roles. */
    private const string BASE_ROLE = 'ROLE_USER';
    /** The firewall a signed-in user belongs to (config/packages/security.yaml). */
    private const string FIREWALL = 'main';

    public function __construct(
        private TokenStorageInterface $tokens,
        private WorkspaceRolesInterface $roles,
    ) {
    }

    public function actAs(string $role, callable $work): mixed
    {
        if (!\array_key_exists($role, $this->roles->roles())) {
            throw new \InvalidArgumentException(\sprintf('There is no role "%s".', $role));
        }
        $user = new InMemoryUser(self::IDENTIFIER, null, [self::BASE_ROLE, $role]);
        $previous = $this->tokens->getToken();
        $this->tokens->setToken(new UsernamePasswordToken($user, self::FIREWALL, $user->getRoles()));
        try {
            return $work();
        } finally {
            $this->tokens->setToken($previous);
        }
    }
}
