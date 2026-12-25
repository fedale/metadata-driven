<?php

declare(strict_types=1);

namespace App\Module\Access\Contract;

/**
 * Whom a role is for: the workspace's members, or the people of its portals
 * (docs/portal.md). A role is one or the other, never both, so that a back-office role can't
 * reach a frontend by mistake, nor a portal role the back office. It's set when the role is made
 * (WorkspaceRoles keeps it), and never changes.
 */
enum RoleAudience: string
{
    case Members = 'members';
    case Portal = 'portal';

    /** The RBAC ids of portal identities: "portal:<uuid>" (PortalIdentity::rbacId()). */
    public const string PORTAL_PREFIX = 'portal:';

    /** The roles an RBAC id may hold: a portal identity's are portal roles, anyone else's members'. */
    public static function of(string $identifier): self
    {
        return str_starts_with($identifier, self::PORTAL_PREFIX) ? self::Portal : self::Members;
    }

    /**
     * Whether a role for this audience may give the permission. A portal role gives records and
     * fields only: never the administration (admin.*), personal API tokens, the assistant,
     * dashboards of one's own, nor a workflow's run, which are the back office's.
     */
    public function allows(string $permission): bool
    {
        return self::Members === $this
            || null !== Permissions::recordOf($permission)
            || null !== Permissions::fieldOf($permission);
    }
}
