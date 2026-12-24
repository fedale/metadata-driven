<?php

declare(strict_types=1);

namespace App\Module\Access\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RoleEditabilityInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;

final class RoleEditability implements RoleEditabilityInterface
{
    public function __construct(
        private readonly WorkspaceRolesInterface $roles,
        private readonly AccessCheckerInterface $access,
    ) {
    }

    public function isEditable(string $role): bool
    {
        foreach ([$role, ...$this->roles->rolesContaining($role)] as $changed) {
            if (Permissions::SUPER_ADMIN_ROLE === $changed) {
                return false;
            }
            foreach ($this->roles->permissionsOf($changed) as $permission) {
                if (!$this->access->holds($permission)) {
                    return false;
                }
            }
        }
        // Not to take from those above: whoever holds it holds nothing you couldn't give.
        foreach ($this->holdersOf($role) as $email) {
            foreach ($this->roles->assignmentsOf($email) as $item) {
                if (!$this->access->canGrant($item)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function holdersOf(string $role): array
    {
        $emails = [];
        foreach ([$role, ...$this->roles->rolesContaining($role)] as $holding) {
            $emails = [...$emails, ...$this->roles->assigneesOf($holding)];
        }

        return array_values(array_unique($emails));
    }
}
