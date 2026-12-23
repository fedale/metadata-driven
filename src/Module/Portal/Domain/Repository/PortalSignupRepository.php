<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Repository;

use App\Module\Portal\Domain\Model\PortalSignup;

/**
 * The current workspace's sign-ups waiting for their address to be confirmed (its data schema's
 * portal_signup), each with the SHA-256 of the token its mail carries.
 */
interface PortalSignupRepository
{
    /** Stores it, replacing the pending sign-up of the same address to the same portal. */
    public function replace(PortalSignup $signup, string $tokenHash): void;

    /** The sign-up of the token, unless it expired. */
    public function pending(string $tokenHash, \DateTimeImmutable $now): ?PortalSignup;

    /** Deletes it, in one statement: false if it was gone already (another request took it). */
    public function take(PortalSignup $signup): bool;

    /**
     * Deletes the sign-ups expired before the date.
     *
     * @return int how many
     */
    public function deleteExpired(\DateTimeImmutable $before): int;
}
