<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Repository;

use App\Module\User\Domain\Model\PasswordLinkKind;
use Symfony\Component\Uid\Uuid;

/**
 * core.app_user_password_reset: the links to choose a password, a reset or a welcome
 * (PasswordLinkKind). Accounts are global, so are their links. Tokens are looked up by their
 * SHA-256.
 */
interface PasswordResetRepository
{
    /**
     * The account's new link, in place of any it had pending, of either kind: one at a time.
     */
    public function replace(Uuid $userId, string $tokenHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt, PasswordLinkKind $kind = PasswordLinkKind::Reset): void;

    /**
     * Drops the account's pending links, of either kind: they were mailed to an address it no
     * longer has.
     */
    public function cancel(Uuid $userId): void;

    /**
     * The email of the account a pending link is for (not used, not expired), and its kind. Null
     * otherwise.
     *
     * @return array{email: string, kind: PasswordLinkKind}|null
     */
    public function pending(string $tokenHash, \DateTimeImmutable $now): ?array;

    /**
     * Uses the pending reset, once: false when another request used it first.
     */
    public function use(string $tokenHash, \DateTimeImmutable $now): bool;
}
