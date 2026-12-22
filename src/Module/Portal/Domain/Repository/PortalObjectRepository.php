<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Repository;

use App\Module\Portal\Domain\Model\PortalObject;

/**
 * The current workspace's portal objects (its data schema's portal_object).
 */
interface PortalObjectRepository
{
    public function find(string $object): ?PortalObject;

    /**
     * @return array<string, PortalObject> by object name
     */
    public function all(): array;

    /** Inserts it, or changes its email field. */
    public function save(PortalObject $object): void;

    /** Deletes it, with its identities and their links (the foreign keys cascade). */
    public function delete(string $object): void;

    public function rename(string $object, string $newName): void;

    /** Every portal object whose email field is $field gets $newName instead (null: none). */
    public function renameEmailField(string $object, string $field, ?string $newName): void;
}
