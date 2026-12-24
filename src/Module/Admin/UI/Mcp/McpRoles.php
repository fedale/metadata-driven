<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\RoleEditabilityInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;

/**
 * The roles as the MCP tools give them: a role's record permissions by object, its other
 * permissions and the roles it includes as they are (the tools change the first only), and
 * whether the caller may change it, as the roles page tells (RoleEditability).
 */
final readonly class McpRoles
{
    public function __construct(
        private WorkspaceRolesInterface $roles,
        private RecordPoliciesInterface $policies,
        private RoleEditabilityInterface $editability,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(string $role): array
    {
        $records = [];
        $other = [];
        foreach ($this->roles->permissionsOf($role) as $permission) {
            $record = Permissions::recordOf($permission);
            if (null === $record) {
                $other[] = $permission;
            } else {
                $records[$record[0]][] = $record[1]->value;
            }
        }
        ksort($records);
        $conditional = [];
        foreach ($this->policies->ofRole($role) as $policy) {
            $conditional[] = $policy->object.'.'.$policy->action->value;
        }

        return [
            'role' => $role,
            'description' => $this->roles->roles()[$role] ?? null,
            'records' => (object) $records,
            // Set on the roles page: these record actions hold only on the records matching conditions.
            'conditional' => $conditional,
            'permissions' => $other,
            'includes' => $this->roles->childRolesOf($role),
            'editable' => $this->editability->isEditable($role),
        ];
    }
}
