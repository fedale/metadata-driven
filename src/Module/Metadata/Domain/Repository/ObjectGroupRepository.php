<?php

declare(strict_types=1);

namespace App\Module\Metadata\Domain\Repository;

/**
 * The rows of the current workspace's groups of objects.
 */
interface ObjectGroupRepository
{
    /**
     * @return list<array{id: string, name: string, label: string}> by label
     */
    public function groups(): array;

    /**
     * @return array<string, list<string>> object ids by group id
     */
    public function members(): array;

    public function insertGroup(string $id, string $name, string $label): void;

    public function relabelGroup(string $id, string $label): void;

    public function deleteGroup(string $id): void;

    public function insertMember(string $groupId, string $objectId): void;

    public function deleteMember(string $groupId, string $objectId): void;
}
