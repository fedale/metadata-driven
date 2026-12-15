<?php

declare(strict_types=1);

namespace App\Module\Admin\UI;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;

/**
 * Who may change a role from the admin, as the role pages (AdminRoleController,
 * AdminRolePolicyController) check it: editing a role changes every role containing it, so each
 * must give nothing you don't hold, and whoever holds any of them must hold nothing you couldn't
 * give. The super admin role is never edited there.
 */
final class RoleEditability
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

    /**
     * Who holds the role, directly or through a role containing it: members or not, from the
     * assignments themselves (a member removed keeps theirs; an email may get one ahead of its
     * account).
     *
     * @return list<string> emails
     */
    public function holdersOf(string $role): array
    {
        $emails = [];
        foreach ([$role, ...$this->roles->rolesContaining($role)] as $holding) {
            $emails = [...$emails, ...$this->roles->assigneesOf($holding)];
        }

        return array_values(array_unique($emails));
    }
}
