<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

use App\Module\Metadata\Contract\Dto\ObjectGroup\ObjectGroupDto;
use App\Module\Metadata\Contract\Exception\MetadataException;

/**
 * The groups of objects of the current workspace: named sets an admin builds, an object in any
 * number of them. A group points at its objects by id: a rename keeps an object in it, a purge
 * takes it out; an archived object stays, its id still listed.
 */
interface ObjectGroupsInterface
{
    /**
     * @return list<ObjectGroupDto> by label
     */
    public function groups(): array;

    /**
     * @return string the group's id
     *
     * @throws MetadataException a malformed or taken name, an empty or long label
     */
    public function createGroup(string $name, string $label): string;

    /**
     * @throws MetadataException no such group, an empty or long label
     */
    public function relabelGroup(string $id, string $label): void;

    /**
     * Its objects stay, out of it.
     *
     * @throws MetadataException no such group
     */
    public function deleteGroup(string $id): void;

    /**
     * @throws MetadataException no such group or object, or an object in the group already
     */
    public function addObject(string $groupId, string $objectId): void;

    /**
     * @throws MetadataException no such group, or an object not in it
     */
    public function removeObject(string $groupId, string $objectId): void;
}
