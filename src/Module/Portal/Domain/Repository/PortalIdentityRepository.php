<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Repository;

use App\Module\Portal\Domain\Model\PortalIdentity;
use Symfony\Component\Uid\Uuid;

/**
 * The current workspace's portal identities (its data schema's portal_identity).
 */
interface PortalIdentityRepository
{
    public function find(Uuid $id): ?PortalIdentity;

    /**
     * The object's identity with the address: an email is unique per portal object, the same
     * person may have one in another.
     *
     * @param string $email compared lowercase
     */
    public function findByEmail(string $object, string $email): ?PortalIdentity;

    public function findByRecord(string $object, string $recordId): ?PortalIdentity;

    /**
     * @param list<string> $recordIds
     *
     * @return array<string, PortalIdentity> by record id
     */
    public function findByRecords(string $object, array $recordIds): array;

    /**
     * @return list<PortalIdentity> by email
     */
    public function all(?string $object = null): array;

    public function countOf(string $object): int;

    /** Every portal object's, whatever their status: what the plan's portal_users counts. */
    public function count(): int;

    /** Inserts or updates it. */
    public function save(PortalIdentity $identity): void;

    /** Deletes it with its links. */
    public function delete(PortalIdentity $identity): void;
}
