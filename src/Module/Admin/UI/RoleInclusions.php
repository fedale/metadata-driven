<?php

declare(strict_types=1);

namespace App\Module\Admin\UI;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;

/**
 * The roles a role includes, as its form (AdminRoleController) offers them, and what each brings:
 * every permission it gives, through the roles it includes in turn, with its conditions.
 */
final class RoleInclusions
{
    public function __construct(
        private readonly WorkspaceRolesInterface $roles,
        private readonly AccessCheckerInterface $access,
        private readonly RecordPoliciesInterface $policies,
    ) {
    }

    /**
     * The roles you may put in the role, or take out of it: those you could give someone. Never
     * the role itself or one containing it (a circle), nor the super admin role, which would make
     * a super admin of everyone holding this one.
     *
     * Roles of the role's own audience only: a portal role includes portal roles, a member's
     * role members' roles.
     *
     * @param string|null $role null: a role not created yet
     *
     * @return list<string>
     */
    public function offeredTo(?string $role, RoleAudience $audience = RoleAudience::Members): array
    {
        $excluded = [Permissions::SUPER_ADMIN_ROLE, ...(null === $role ? [] : [$role, ...$this->roles->rolesContaining($role)])];

        return array_values(array_filter(
            array_diff(array_keys($this->roles->roles($audience)), $excluded),
            $this->access->canGrant(...),
        ));
    }

    /**
     * The roles it includes already and you couldn't give: they stay as they are, and are shown.
     *
     * @return list<string>
     */
    public function keptIn(string $role): array
    {
        return array_values(array_diff($this->roles->childRolesOf($role), $this->offeredTo($role, $this->roles->audienceOf($role))));
    }

    /**
     * Every permission the role gives, its own and those of the roles it includes, at any depth.
     *
     * @return array<string, bool> by permission: whether it comes with conditions only (the
     *                             widest wins: a plain one among them is enough for false)
     */
    public function givenBy(string $role): array
    {
        $gives = [];
        $seen = [];
        $queue = [$role];
        while (null !== $current = array_shift($queue)) {
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            if (Permissions::SUPER_ADMIN_ROLE === $current) {
                // It lists no permission: it gives them all.
                return array_fill_keys(array_keys($this->roles->permissions()), false);
            }
            $conditional = [];
            foreach ($this->policies->ofRole($current) as $policy) {
                $conditional[Permissions::record($policy->object, $policy->action)] = true;
            }
            foreach ($this->roles->permissionsOf($current) as $permission) {
                $gives[$permission] = ($gives[$permission] ?? true) && isset($conditional[$permission]);
            }
            $queue = [...$queue, ...$this->roles->childRolesOf($current)];
        }
        ksort($gives);

        return $gives;
    }
}
