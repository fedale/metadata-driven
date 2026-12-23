<?php

declare(strict_types=1);

namespace App\Module\Portal\Application\Security;

use App\Module\Portal\Application\PortalLinks;
use App\Module\Portal\Contract\PortalPrincipalInterface;
use App\Module\Portal\Domain\Model\PortalIdentity;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherAwareInterface;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A portal identity signed in, on the portal firewall only, to the portal of its object: the
 * pages of another portal object's portal see no one signed in (PortalRequestGuard).
 *
 * Its identifier is its RBAC id, "portal:<id>", never its email: fedale/rbac-bundle's voter and
 * role injection read the roles of getUserIdentifier(), and a member of the workspace with the
 * same address would otherwise lend it their roles. The sign-in form takes a login value instead
 * (PortalUserProvider loads by either).
 */
final class PortalUser implements PortalPrincipalInterface, UserInterface, PasswordAuthenticatedUserInterface, PasswordHasherAwareInterface, EquatableInterface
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
        private readonly string $object,
        private readonly bool $passwordChangeRequired,
        private readonly string $recordId,
    ) {
    }

    public static function of(PortalIdentity $identity, string $workspaceId): self
    {
        $hash = $identity->passwordHash() ?? throw new \LogicException('An identity with no password may not sign in.');

        return new self($identity->rbacId(), $identity->id->toRfc4122(), $identity->email(), $hash, $workspaceId, $identity->object, $identity->isPasswordChangeRequired(), $identity->recordId);
    }

    /** The portal object whose portal it signed in to. */
    public function getObject(): string
    {
        return $this->object;
    }

    /** The id of its record, of getObject(): what $MY_RECORD.<object> stands for in a rule. */
    public function getRecordId(): string
    {
        return $this->recordId;
    }

    public function portalObject(): string
    {
        return $this->object;
    }

    public function portalRecordId(): string
    {
        return $this->recordId;
    }

    /**
     * A password the admin gave, to change before anything else; as the session carries it,
     * reloaded on every request (PortalUserProvider::refreshUser()).
     */
    public function isPasswordChangeRequired(): bool
    {
        return $this->passwordChangeRequired;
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
