<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Model;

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

    /**
     * One session per account (SECURITY_SINGLE_SESSION): the stamp of the current session, renewed on
     * every sign-in; a session holding another one is signed out. Null: never renewed.
     */
    private ?string $sessionStamp = null;

    /** Until when the current session may still be in use; null: signed out. */
    private ?\DateTimeImmutable $sessionActiveUntil = null;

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

    public function changePasswordHash(string $passwordHash): void
    {
        $this->passwordHash = $passwordHash;
    }

    public function recordLogin(\DateTimeImmutable $at): void
    {
        $this->lastLoginAt = $at;
    }

    /**
     * A new session replaces the others: they hold the old stamp.
     */
    public function startSession(string $stamp, \DateTimeImmutable $activeUntil): void
    {
        $this->sessionStamp = $stamp;
        $this->sessionActiveUntil = $activeUntil;
    }

    /**
     * The current session (the one holding $stamp) was used: it may be in use until $activeUntil,
     * or later if it already could. Another session's use changes nothing.
     */
    public function extendSession(string $stamp, \DateTimeImmutable $activeUntil): void
    {
        if ($stamp !== $this->sessionStamp) {
            return;
        }
        if (null === $this->sessionActiveUntil || $this->sessionActiveUntil < $activeUntil) {
            $this->sessionActiveUntil = $activeUntil;
        }
    }

    /**
     * The current session signed out: no session is in use any more. The stamp stays, so a copy of
     * that session stays signed out too.
     */
    public function endSession(string $stamp): void
    {
        if ($stamp === $this->sessionStamp) {
            $this->sessionActiveUntil = null;
        }
    }

    public function getSessionStamp(): ?string
    {
        return $this->sessionStamp;
    }

    public function getSessionActiveUntil(): ?\DateTimeImmutable
    {
        return $this->sessionActiveUntil;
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

    public function deactivate(): void
    {
        $this->isActive = false;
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
     * The language chosen in the profile; null: the browser's.
     */
    public function getLocale(): ?string
    {
        return $this->profile?->getLocale();
    }

    /**
     * The colour theme chosen in the profile, light or dark; null: the system's.
     */
    public function getTheme(): ?string
    {
        return $this->profile?->getTheme();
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
