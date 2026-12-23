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

    /** Inserts it, or changes its email field, its login fields, its default role and its sign-up. */
    public function save(PortalObject $object): void;

    /** Deletes it, with its identities and their links (the foreign keys cascade). */
    public function delete(string $object): void;

    public function rename(string $object, string $newName): void;

    /**
     * The field renamed ($newName) or gone (null): the email field and the login fields of the
     * portal object follow, a login field gone leaving the list.
     */
    public function renameField(string $object, string $field, ?string $newName): void;

    /** The role renamed ($newName) or deleted (null): the portal objects' default and sign-up roles follow. */
    public function renameRole(string $role, ?string $newName): void;
}
