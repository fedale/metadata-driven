<?php

declare(strict_types=1);

namespace App\Module\Portal\Application\Security;

use App\Module\Portal\Application\PortalLinks;
use App\Module\Portal\Domain\Model\PortalIdentity;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherAwareInterface;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A portal identity signed in, on the portal firewall only.
 *
 * Its identifier is its RBAC id, "portal:<id>", never its email: fedale/rbac-bundle's voter and
 * role injection read the roles of getUserIdentifier(), and a member of the workspace with the
 * same address would otherwise lend it their roles. The email is what the sign-in form takes
 * (PortalUserProvider loads by either).
 */
final class PortalUser implements UserInterface, PasswordAuthenticatedUserInterface, PasswordHasherAwareInterface, EquatableInterface
{
    /** What every portal user holds, and what the portal's pages ask for (security.yaml). */
    public const string ROLE = 'ROLE_PORTAL';

    /**
     * @param non-empty-string $identifier
     */
    private function __construct(
        private readonly string $identifier,
        private readonly string $id,
        private readonly string $email,
        private readonly string $password,
        private readonly string $workspaceId,
    ) {
    }

    public static function of(PortalIdentity $identity, string $workspaceId): self
    {
        $hash = $identity->passwordHash() ?? throw new \LogicException('An identity with no password may not sign in.');

        return new self($identity->rbacId(), $identity->id->toRfc4122(), $identity->email(), $hash, $workspaceId);
    }

    public function getUserIdentifier(): string
    {
        return $this->identifier;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getWorkspaceId(): string
    {
        return $this->workspaceId;
    }

    public function getRoles(): array
    {
        return [self::ROLE];
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function getPasswordHasherName(): string
    {
        return PortalLinks::HASHER;
    }

    /**
     * A session stays signed in while the identity is the same, in the same workspace, with the
     * same password: a password changed (a reset) signs its other sessions out, and a session
     * replayed on another workspace's host finds another identity, or none.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $user->id === $this->id
            && $user->workspaceId === $this->workspaceId
            && hash_equals($this->password, $user->password);
    }

    public function eraseCredentials(): void
    {
    }
}
