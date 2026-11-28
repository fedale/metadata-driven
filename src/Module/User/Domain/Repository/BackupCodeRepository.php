<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Repository;

use Symfony\Component\Uid\Uuid;

/**
 * The backup codes of two-factor authentication, kept as SHA-256 hashes, each usable once.
 */
interface BackupCodeRepository
{
    /**
     * @param list<string> $hashes the account's codes from now on, the others gone
     */
    public function replace(Uuid $userId, array $hashes): void;

    /**
     * Uses a code: true when it was one of the account's, which it is no longer.
     */
    public function use(Uuid $userId, string $hash): bool;

    public function count(Uuid $userId): int;

    public function deleteAll(Uuid $userId): void;
}
