<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Model;

use App\Module\User\Contract\Dto\Profile;
use App\Module\User\Domain\Exception\InvalidUser;
use Symfony\Component\Uid\Uuid;

/**
 * Who can sign in: the login identity only. Personal data lives in UserProfile.
 */
class User
{
    private string $email;
    private bool $isActive = true;

    /** May enter the system console, its workspaces' and system admins' (set from the command line). */
    private bool $isSystemAdmin = false;
    private ?UserProfile $profile = null;
    private \DateTimeImmutable $createdAt;
    private ?\DateTimeImmutable $lastLoginAt = null;
    /** When its owner first followed a link only mailed to the address (a reset): proved theirs. */
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    /** Two-factor authentication: the TOTP key, encrypted (never in clear here); null: off. */
    private ?string $totpSecret = null;
    private ?\DateTimeImmutable $totpEnabledAt = null;

    /**
     * The password is not the account's own yet (an admin created the account): it must choose one
     * before anything else (docs/internal/user-creation-plan.md).
     */
    private bool $passwordChangeRequired = false;

    /** Raised to forget every trusted device of the account (their cookies carry it). */
    private int $trustedDeviceVersion = 0;

    /**
     * @param string $passwordHash already hashed: the domain never sees a plain password
     */
    public function __construct(
        private Uuid $id,
        string $email,
        private string $passwordHash,
    ) {
        $this->email = self::normalizeEmail($email);
        $this->createdAt = new \DateTimeImmutable();
    }

    /**
     * Emails are compared case-insensitively: they are stored lowercase.
     */
    public static function normalizeEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw InvalidUser::invalidEmail($email);
        }

        return $email;
    }

    public function attachProfile(UserProfile $profile): void
    {
        $this->profile = $profile;
    }

    /**
     * Another hash of the same password (a rehash on sign-in): what the account chose stays as it is.
     */
    public function changePasswordHash(string $passwordHash): void
    {
        $this->passwordHash = $passwordHash;
    }

    /**
     * A password the account chose itself: a change, a reset, the welcome link.
     */
    public function choosePassword(string $passwordHash): void
    {
        $this->passwordHash = $passwordHash;
        $this->passwordChangeRequired = false;
    }

    /**
     * The password was given by someone else: the account must choose its own.
     */
    public function requirePasswordChange(): void
    {
        $this->passwordChangeRequired = true;
    }

    public function isPasswordChangeRequired(): bool
    {
        return $this->passwordChangeRequired;
    }

    /**
     * Turns two-factor authentication on, with the key encrypted already.
     */
    public function enableTotp(string $encryptedSecret, \DateTimeImmutable $at): void
    {
        $this->totpSecret = $encryptedSecret;
        $this->totpEnabledAt = $at;
    }

    /**
     * Turns it off, its trusted devices forgotten.
     */
    public function disableTotp(): void
    {
        $this->totpSecret = null;
        $this->totpEnabledAt = null;
        $this->forgetTrustedDevices();
    }

    public function forgetTrustedDevices(): void
    {
        ++$this->trustedDeviceVersion;
    }

    public function isTotpEnabled(): bool
    {
        return null !== $this->totpSecret;
    }

    public function getTotpSecret(): ?string
    {
        return $this->totpSecret;
    }

    public function getTotpEnabledAt(): ?\DateTimeImmutable
    {
        return $this->totpEnabledAt;
    }

    public function getTrustedDeviceVersion(): int
    {
        return $this->trustedDeviceVersion;
    }

    /**
     * A link only mailed to the address was followed (a reset; not an invitation nor the welcome
     * link, shown to an admin too): the address is the owner's. The first time is kept.
     */
    public function verifyEmail(\DateTimeImmutable $at): void
    {
        $this->emailVerifiedAt ??= $at;
    }

    /**
     * A new address, proved by the link mailed to it: verified from now.
     */
    public function changeEmail(string $email, \DateTimeImmutable $at): void
    {
        $this->email = self::normalizeEmail($email);
        $this->emailVerifiedAt = $at;
    }

    public function getEmailVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function recordLogin(\DateTimeImmutable $at): void
    {
        $this->lastLoginAt = $at;
    }

    public function grantSystemAdmin(): void
    {
        $this->isSystemAdmin = true;
    }

    public function revokeSystemAdmin(): void
    {
        $this->isSystemAdmin = false;
    }

    public function isSystemAdmin(): bool
    {
        return $this->isSystemAdmin;
    }

    /**
     * The account signs in nowhere any more; what it has (profile, memberships, roles) stays.
     */
    public function deactivate(): void
    {
        $this->isActive = false;
    }

    public function activate(): void
    {
        $this->isActive = true;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getProfile(): ?UserProfile
    {
        return $this->profile;
    }

    /**
     * The name shown in the UI: the profile's full name, or the email.
     */
    public function getDisplayName(): string
    {
        $name = $this->profile?->getFullName() ?? '';

        return '' !== $name ? $name : $this->email;
    }

    /**
     * The language chosen in the profile, an enabled locale or auto (the browser's); null: inherited.
     */
    public function getLocale(): ?string
    {
        return $this->profile?->getLocale();
    }

    /**
     * The colour theme chosen in the profile, light, dark or auto; null: inherited.
     */
    public function getTheme(): ?string
    {
        return $this->profile?->getTheme();
    }

    /**
     * The formats chosen in the profile (time zone, date, time, number, first day of the week),
     * each null when inherited.
     *
     * @return array<string, string|null>
     */
    public function getFormats(): array
    {
        return $this->profile?->getFormats() ?? array_fill_keys(Profile::FORMATS, null);
    }

    /**
     * The version of the profile's photo; null: none, the initials instead.
     */
    public function getPhoto(): ?string
    {
        return $this->profile?->getPhoto();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }
}
