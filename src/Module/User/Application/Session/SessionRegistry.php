<?php

declare(strict_types=1);

namespace App\Module\User\Application\Session;

/**
 * The sessions of the accounts (docs/access.md, "Your sessions"): one record per browser signed in.
 * A session whose record is revoked, or gone, is signed out at its next request (UserProvider).
 *
 * Revoking returns the "keep me signed in" series of the sessions revoked: their tokens are
 * deleted by the caller (UserSessions), wherever the records are kept.
 */
interface SessionRegistry
{
    public function start(SessionRecord $session): void;

    public function find(string $id): ?SessionRecord;

    /**
     * The session a "keep me signed in" token belongs to.
     */
    public function findByRememberMeSeries(string $series): ?SessionRecord;

    public function attachRememberMe(string $id, string $series): void;

    /**
     * The session was used at $seenAt: it may be in use until $activeUntil, or later if it already
     * could. A revoked one stays as it is.
     */
    public function touch(string $id, \DateTimeImmutable $seenAt, \DateTimeImmutable $activeUntil): void;

    /**
     * @return list<SessionRecord> the account's sessions that may be in use at $now, the latest seen first
     */
    public function activeFor(string $userId, \DateTimeImmutable $now): array;

    /**
     * @return list<string> the remember-me series of the session, if it was revoked now
     */
    public function revoke(string $id, \DateTimeImmutable $at): array;

    /**
     * Revokes the account's sessions, all of them or all but $keepId.
     *
     * @return list<string> the remember-me series of the sessions revoked
     */
    public function revokeAllExcept(string $userId, ?string $keepId, \DateTimeImmutable $at): array;

    /**
     * Revokes the account's sessions in one workspace (its membership was removed).
     *
     * @return list<string> the remember-me series of the sessions revoked
     */
    public function revokeInWorkspace(string $userId, string $workspaceId, \DateTimeImmutable $at): array;

    /**
     * Deletes the records revoked, or past their lifetime, before $before.
     *
     * @return int the records deleted
     */
    public function purge(\DateTimeImmutable $before): int;
}
