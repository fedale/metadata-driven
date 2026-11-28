<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security;

use App\Module\User\Domain\Model\User;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The user as Symfony Security sees it: a snapshot of the domain User, plus the roles
 * assigned in the RBAC tables, and the workspace it was loaded for.
 *
 * The workspace binds a session to it: this object is what the session keeps from the sign-in,
 * compared on every request with the user loaded again for the request's workspace
 * (isEqualTo()). It binds a remember-me cookie too, as a signature property (security.yaml).
 */
final class SecurityUser implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    public const string BASE_ROLE = 'ROLE_USER';

    /**
     * Not promoted, so that it has a default: a user kept by a session of before workspaces is
     * unserialized with null here, which no request's workspace equals.
     */
    private ?string $workspaceId = null;

    /**
     * One session per account (SECURITY_SINGLE_SESSION): the stamp of the session this user was signed
     * in with, compared by isEqualTo(). Not promoted, like $workspaceId: a session of before has
     * none, which equals a user whose stamp was never renewed.
     */
    private ?string $sessionStamp = null;

    /** Until when the account's current session may be in use; null: none is. Not compared. */
    private ?\DateTimeImmutable $sessionActiveUntil = null;

    /**
     * @param list<string> $assignedRoles
     */
    public function __construct(
        private readonly string $id,
        private readonly string $email,
        private readonly string $passwordHash,
        private readonly string $displayName,
        private readonly array $assignedRoles = [],
        private readonly ?string $locale = null,
        ?string $workspaceId = null,
        private readonly ?string $theme = null,
        ?string $sessionStamp = null,
        ?\DateTimeImmutable $sessionActiveUntil = null,
    ) {
        $this->workspaceId = $workspaceId;
        $this->sessionStamp = $sessionStamp;
        $this->sessionActiveUntil = $sessionActiveUntil;
    }

    /**
     * @param list<string> $assignedRoles
     */
    public static function fromUser(User $user, array $assignedRoles, ?string $workspaceId = null): self
    {
        return new self($user->getId()->toRfc4122(), $user->getEmail(), $user->getPasswordHash(), $user->getDisplayName(), $assignedRoles, $user->getLocale(), $workspaceId, $user->getTheme(), $user->getSessionStamp(), $user->getSessionActiveUntil());
    }

    /**
     * The RBAC assignments are keyed by this identifier: the email.
     */
    public function getUserIdentifier(): string
    {
        return '' !== $this->email ? $this->email : throw new \LogicException('A user has an email.');
    }

    public function getRoles(): array
    {
        return array_values(array_unique([self::BASE_ROLE, ...$this->assignedRoles]));
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * The workspace the user was loaded for; empty without one (a command in the system session).
     * A remember-me signature property: a string.
     */
    public function getWorkspaceId(): string
    {
        return $this->workspaceId ?? '';
    }

    /**
     * The stamp of the session; empty when it was never renewed. A remember-me signature
     * property: a cookie of an older session no longer signs in.
     */
    public function getSessionStamp(): string
    {
        return $this->sessionStamp ?? '';
    }

    public function getSessionActiveUntil(): ?\DateTimeImmutable
    {
        return $this->sessionActiveUntil;
    }

    /**
     * The account's session was just renewed (StartSessionOnLogin): this object is the user of the
     * new token and of the passport the remember-me cookie is signed from, so it takes the new stamp
     * in place, before either is stored.
     */
    public function renewSession(string $stamp, \DateTimeImmutable $activeUntil): void
    {
        $this->sessionStamp = $stamp;
        $this->sessionActiveUntil = $activeUntil;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    /**
     * The language chosen in the profile; null: the browser's. Not compared by isEqualTo():
     * changing it keeps the session.
     */
    public function getLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * The colour theme chosen in the profile, light or dark; null: the system's (or the browser's
     * md_theme cookie). Not compared by isEqualTo(): changing it keeps the session.
     */
    public function getTheme(): ?string
    {
        return $this->theme;
    }

    /**
     * Compares the user of the session with the one reloaded on every request. A changed
     * password or changed roles sign the session out: the roles of a token are fixed at
     * sign-in, so a revoked role (ROLE_SUPER_ADMIN) would otherwise keep working until logout.
     * With a remember-me cookie the user is signed back in at once, with the new roles.
     *
     * Another workspace signs it out too: a session opened in one workspace, presented to another
     * (a cookie copied to its host, or shared by a cookie_domain), even by a member of both.
     *
     * So does a sign-in anywhere else when there is one session per account (SECURITY_SINGLE_SESSION):
     * it renewed the account's stamp. Without that setting the stamp never changes.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self || $user->id !== $this->id || $user->passwordHash !== $this->passwordHash || $user->workspaceId !== $this->workspaceId
            || $user->getSessionStamp() !== $this->getSessionStamp()) {
            return false;
        }
        $roles = $this->getRoles();
        $reloaded = $user->getRoles();
        sort($roles);
        sort($reloaded);

        return $roles === $reloaded;
    }
}
