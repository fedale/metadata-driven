<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security;

use App\Module\User\Application\AccountChoices;
use App\Module\User\Application\PasswordChangeRequirement;
use App\Module\User\Application\Session\SignedInSession;
use App\Module\User\Domain\Model\User;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface as TotpTwoFactorInterface;
use Scheb\TwoFactorBundle\Model\TrustedDeviceInterface;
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
final class SecurityUser implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface, SignedInSession, AccountChoices, PasswordChangeRequirement, TotpTwoFactorInterface, TrustedDeviceInterface
{
    public const string BASE_ROLE = 'ROLE_USER';

    /**
     * Not promoted, so that it has a default: a user kept by a session of before workspaces is
     * unserialized with null here, which no request's workspace equals.
     */
    private ?string $workspaceId = null;

    /**
     * The session's record in the registry (SessionRegistry), compared by isEqualTo(): the
     * provider reloads the user with it only while the record is not revoked. Null: a session of
     * before the registry, registered at its next request (TrackSessionActivity). Not promoted,
     * like $workspaceId.
     */
    private ?string $sessionId = null;

    /** The record's last request, as the provider read it. Not compared. */
    private ?\DateTimeImmutable $sessionLastSeenAt = null;

    /**
     * The version of the profile photo, for the top bar; null: the initials. Not promoted, so that a
     * user kept by a session of before it is unserialized with none. Not compared.
     */
    private ?string $photo = null;

    /**
     * Two-factor authentication: on or off, and the TOTP key, decrypted by the provider for the
     * request. The key is never serialized into the session (__serialize()): the user reloaded on
     * the next request has it again. Not promoted, like the others. Not compared.
     */
    private bool $totpEnabled = false;
    private ?string $totpSecret = null;

    /** The version of the trusted devices: raised, every trusted device asks for a code again. */
    private int $trustedDeviceVersion = 0;

    /**
     * The formats chosen in the profile (Profile::FORMATS => a value, null: inherited). Not
     * promoted, so that a user kept by a session of before them is unserialized with none. Not
     * compared.
     *
     * @var array<string, string|null>
     */
    private array $formats = [];

    /**
     * Whether the account is a system admin of the installation, for the link to the console in
     * the account menu: in a workspace their roles are the workspace's, ROLE_SYSTEM_ADMIN being the
     * console's only. Reloaded with the user on every request, so a revoked flag hides the link at
     * the next one. Not promoted, like the others. Not compared.
     */
    private bool $systemAdmin = false;

    /**
     * The password is not the account's own yet (an admin gave it): every page but the change of
     * password sends there (RequirePasswordChange). Reloaded on every request; a change of
     * password signs the session in again anyway. Not promoted, like the others. Not compared.
     */
    private bool $passwordChangeRequired = false;

    /**
     * @param list<string>               $assignedRoles
     * @param array<string, string|null> $formats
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
        ?string $photo = null,
        bool $totpEnabled = false,
        #[\SensitiveParameter]
        ?string $totpSecret = null,
        int $trustedDeviceVersion = 0,
        array $formats = [],
        bool $systemAdmin = false,
        bool $passwordChangeRequired = false,
    ) {
        $this->workspaceId = $workspaceId;
        $this->photo = $photo;
        $this->totpEnabled = $totpEnabled;
        $this->totpSecret = $totpSecret;
        $this->trustedDeviceVersion = $trustedDeviceVersion;
        $this->formats = $formats;
        $this->systemAdmin = $systemAdmin;
        $this->passwordChangeRequired = $passwordChangeRequired;
    }

    /**
     * @param list<string> $assignedRoles
     */
    public static function fromUser(User $user, array $assignedRoles, ?string $workspaceId = null, #[\SensitiveParameter] ?string $totpSecret = null): self
    {
        return new self($user->getId()->toRfc4122(), $user->getEmail(), $user->getPasswordHash(), $user->getDisplayName(), $assignedRoles, $user->getLocale(), $workspaceId, $user->getTheme(), $user->getPhoto(), $user->isTotpEnabled(), $totpSecret, $user->getTrustedDeviceVersion(), $user->getFormats(), $user->isSystemAdmin(), $user->isPasswordChangeRequired());
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->totpEnabled;
    }

    /**
     * 2FA is on, but its key could not be decrypted (SECURITY_TOTP_KEY missing or changed): the
     * code cannot be checked, so the sign-in must not go on (RefuseUnreadableTwoFactor).
     */
    public function hasUnreadableTotpKey(): bool
    {
        return $this->totpEnabled && (null === $this->totpSecret || '' === $this->totpSecret);
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->email;
    }

    /**
     * An app's codes: 6 digits every 30 seconds, SHA-1. An empty key (SECURITY_TOTP_KEY lost or
     * changed) fails the sign-in: user:2fa:disable turns it off.
     */
    public function getTotpAuthenticationConfiguration(): TotpConfigurationInterface
    {
        return new TotpConfiguration($this->totpSecret ?? '', TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    public function getTrustedTokenVersion(): int
    {
        return $this->trustedDeviceVersion;
    }

    /**
     * Everything but the TOTP key, which no session store keeps.
     *
     * @return array<mixed>
     */
    public function __serialize(): array
    {
        $data = get_object_vars($this);
        unset($data['totpSecret']);

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $property => $value) {
            if (property_exists($this, $property) && 'totpSecret' !== $property) {
                $this->{$property} = $value;
            }
        }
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

    public function getPhoto(): ?string
    {
        return $this->photo;
    }

    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    public function getSessionLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->sessionLastSeenAt;
    }

    /**
     * Binds this user to a session's record: by the provider, reloading the user of a session not
     * revoked; on sign-in (RegisterSessionOnLogin), on the very object of the new token, before the
     * session stores it.
     */
    public function attachSession(string $id, \DateTimeImmutable $lastSeenAt): void
    {
        $this->sessionId = $id;
        $this->sessionLastSeenAt = $lastSeenAt;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    /**
     * The language chosen in the profile, or "auto" (the browser's); null: inherited from the
     * workspace or the system (UserLocale). Not compared by isEqualTo(): changing it keeps the
     * session.
     */
    public function getLocale(): ?string
    {
        return $this->locale;
    }

    /**
     * The colour theme chosen in the profile, light, dark or "auto" (the device's); null: inherited
     * from the workspace or the system (AccountTheme). Not compared by isEqualTo(): changing it keeps
     * the session.
     */
    public function getTheme(): ?string
    {
        return $this->theme;
    }

    public function getFormats(): array
    {
        return $this->formats;
    }

    public function isSystemAdmin(): bool
    {
        return $this->systemAdmin;
    }

    public function isPasswordChangeRequired(): bool
    {
        return $this->passwordChangeRequired;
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
     * So does a revoked session (signed out from the account page, by a password changed, by a
     * sign-in elsewhere with one session per account): the provider reloads it without its id.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self || $user->id !== $this->id || $user->passwordHash !== $this->passwordHash || $user->workspaceId !== $this->workspaceId
            || $user->sessionId !== $this->sessionId) {
            return false;
        }
        $roles = $this->getRoles();
        $reloaded = $user->getRoles();
        sort($roles);
        sort($reloaded);

        return $roles === $reloaded;
    }
}
