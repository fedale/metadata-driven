<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Repository;

use App\Module\User\Domain\Model\Passkey;
use Symfony\Component\Uid\Uuid;

interface PasskeyRepository
{
    /**
     * @return list<Passkey> the account's, the oldest first
     */
    public function ofUser(Uuid $userId): array;

    public function findByCredentialId(string $credentialId): ?Passkey;

    /**
     * The email of the account a passkey is of, which signs in with it.
     */
    public function ownerEmail(Passkey $passkey): ?string;

    /**
     * False when the credential is registered already.
     */
    public function add(Passkey $passkey): bool;

    /**
     * Records a sign-in: the credential with its new counter, and when.
     */
    public function recordUse(Uuid $id, string $credential, \DateTimeImmutable $at): void;

    /**
     * The passkey must be the account's: false otherwise.
     */
    public function rename(Uuid $userId, Uuid $id, string $name): bool;

    /**
     * The passkey must be the account's: false otherwise.
     */
    public function remove(Uuid $userId, Uuid $id): bool;

    public function removeAllOf(Uuid $userId): void;
}
