<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Model;

use Symfony\Component\Uid\Uuid;

/**
 * The credentials of a person who signs in to the workspace's portal: an email and a password,
 * linked to one record of a portal object, which is the person (their name, their data). The
 * identity is never a field of the record, so its password hash never reaches a grid, an export,
 * the API or the history.
 *
 * It belongs to its workspace only, and is no member: the back office's firewall never loads it.
 * Its RBAC id is "portal:<id>" (rbacId()), never its email, which a member of the same workspace
 * may have too.
 */
final class PortalIdentity
{
    /** The prefix of the RBAC ids, and of the identifiers the security layer gives them. */
    public const string RBAC_PREFIX = 'portal:';

    public function __construct(
        public readonly Uuid $id,
        private string $email,
        private ?string $passwordHash,
        private bool $active,
        private ?\DateTimeImmutable $emailVerifiedAt,
        public readonly string $object,
        public readonly string $recordId,
        public readonly \DateTimeImmutable $createdAt,
        private ?\DateTimeImmutable $lastLoginAt = null,
    ) {
    }

    public static function invite(string $email, string $object, string $recordId, \DateTimeImmutable $now): self
    {
        return new self(Uuid::v7(), self::normalize($email), null, true, null, $object, $recordId, $now);
    }

    /** Emails are compared lowercase and stored so, as the members' are. */
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * @return non-empty-string
     */
    public function rbacId(): string
    {
        return self::RBAC_PREFIX.$this->id->toRfc4122();
    }

    public function email(): string
    {
        return $this->email;
    }

    public function passwordHash(): ?string
    {
        return $this->passwordHash;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function emailVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function lastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function status(): PortalIdentityStatus
    {
        // Deactivated first: an invited identity deactivated may not follow its invitation either.
        return match (true) {
            !$this->active => PortalIdentityStatus::Deactivated,
            null === $this->passwordHash => PortalIdentityStatus::Invited,
            default => PortalIdentityStatus::Active,
        };
    }

    /** Whether the security layer lets it sign in: a password chosen, and active. */
    public function maySignIn(): bool
    {
        return PortalIdentityStatus::Active === $this->status();
    }

    /**
     * A password chosen through a link mailed to the address: the address is the person's.
     */
    public function choosePassword(string $hash, \DateTimeImmutable $now): void
    {
        $this->passwordHash = $hash;
        $this->emailVerifiedAt ??= $now;
    }

    public function rehash(string $hash): void
    {
        $this->passwordHash = $hash;
    }

    public function verifyEmail(\DateTimeImmutable $now): void
    {
        $this->emailVerifiedAt = $now;
    }

    /** The record's email changed: the new address is unverified until its link is followed. */
    public function changeEmail(string $email): void
    {
        $email = self::normalize($email);
        if ($email === $this->email) {
            return;
        }
        $this->email = $email;
        $this->emailVerifiedAt = null;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    public function activate(): void
    {
        $this->active = true;
    }

    public function recordLogin(\DateTimeImmutable $at): void
    {
        $this->lastLoginAt = $at;
    }
}
