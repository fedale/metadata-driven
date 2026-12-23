<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Repository;

use Symfony\Component\Uid\Uuid;

/**
 * core.app_user_email_change: a member's change of email, pending until the link mailed to the
 * new address is followed. One at a time per account; the token's SHA-256 only is stored.
 */
interface EmailChangeRepository
{
    /**
     * The account's new request, in place of any it had pending.
     */
    public function replace(Uuid $userId, string $newEmail, string $tokenHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void;

    /**
     * Drops the account's pending request, if any: a new password, the account deactivated.
     */
    public function cancel(Uuid $userId): void;

    /**
     * The account's current email and the new one of a pending request (not used, not expired).
     * Null otherwise.
     *
     * @return array{email: string, new_email: string}|null
     */
    public function pending(string $tokenHash, \DateTimeImmutable $now): ?array;

    /**
     * Uses the pending request, once: false when another request used it first.
     */
    public function use(string $tokenHash, \DateTimeImmutable $now): bool;
}
