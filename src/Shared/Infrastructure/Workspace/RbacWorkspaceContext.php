<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace;

use Fedale\RbacBundle\Contract\TenantContextInterface;

/**
 * The current workspace for fedale/rbac-bundle (tenancy.context in fedale_rbac.yaml): its id, a
 * UUID, which keys the bundle's cache and its graphs in memory. Each workspace has RBAC tables of
 * its own (in its data schema, in the search_path), so the bundle needs nothing else: its
 * assignments all stay in its 'global' workspace.
 *
 * With no workspace, 'global', which no workspace id ever is; nobody has a role or a permission there
 * (WorkspaceItemStorage and its siblings).
 */
final class RbacWorkspaceContext implements TenantContextInterface
{
    public function __construct(private readonly ConnectionCurrentWorkspace $current)
    {
    }

    public function getTenantId(): string
    {
        return $this->current->workspace()->id ?? self::GLOBAL;
    }
}
