<?php

declare(strict_types=1);

namespace App\Module\Access\Application;

use App\Module\Access\Application\Policy\RecordPolicies;
use App\Module\Access\Contract\Event\RoleDeleted;
use App\Module\Access\Contract\Event\RoleRenamed;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Shared\Transaction\TransactionRunner;
use App\Shared\Workspace\CurrentWorkspace;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\AssignmentStorageInterface;
use Fedale\RbacBundle\Contract\ItemStorageInterface;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Through fedale/rbac-bundle, whose tables are the current workspace's (its data schema is in the
 * session's search_path).
 */
final class WorkspaceRoles implements WorkspaceRolesInterface
{
    /** As the roles rbac:item:add makes by hand: ROLE_ and capitals, as Symfony expects them. */
    private const string ROLE_NAME = '/^ROLE_[A-Z0-9_]{1,59}$/';

    /**
     * The roles that are not the members', with their audience: a table of the module's own, in
     * the workspace's data schema. Not the RBAC item's data: the bundle caches its items and
     * writes no data, so a role's audience written there would not be read until its cache
     * cleared. A role with no row is the members' (every role made before audiences, or by
     * rbac:item:add).
     */
    private const string AUDIENCES = 'auth_role_audience';

    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionRunner $transactions,
        private readonly ItemStorageInterface $items,
        private readonly AssignmentStorageInterface $assignments,
        private readonly RbacManagerInterface $rbac,
        private readonly RecordPolicies $policies,
        private readonly EventDispatcherInterface $events,
        private readonly CurrentWorkspace $workspace,
    ) {
    }

    public function roles(?RoleAudience $audience = RoleAudience::Members): array
    {
        $audiences = null === $audience ? [] : $this->audiences();
        $roles = [];
        foreach ($this->items->allItems() as $item) {
            if ($item->isRole() && (null === $audience || ($audiences[$item->name] ?? RoleAudience::Members) === $audience)) {
                $roles[$item->name] = $item->description;
            }
        }
        ksort($roles);

        return $roles;
    }

    public function audienceOf(string $role): RoleAudience
    {
        $item = $this->items->getItem($role);
        if (null === $item || !$item->isRole()) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no role of this workspace.', $role));
        }

        return $this->audiences()[$role] ?? RoleAudience::Members;
    }

    public function rolesOf(string $email): array
    {
        $roles = array_values(array_intersect($this->assignments->getAssignments($email), array_keys($this->roles(RoleAudience::of($email)))));
        sort($roles);

        return $roles;
    }

    public function assignmentsOf(string $email): array
    {
        $items = array_values($this->assignments->getAssignments($email));
        sort($items);

        return $items;
    }

    public function revokeAll(string $email): void
    {
        foreach ($this->assignmentsOf($email) as $item) {
            $this->rbac->revoke($email, $item);
        }
    }

    public function moveAssignments(string $email, string $newEmail): void
    {
        // Through the RBAC manager, not the table: its memoized assignments stay right.
        foreach ($this->assignmentsOf($email) as $item) {
            $this->rbac->assign($newEmail, $item);
            $this->rbac->revoke($email, $item);
        }
    }

    public function permissions(): array
    {
        $permissions = [];
        foreach ($this->items->allItems() as $item) {
            if ($item->isPermission()) {
                $permissions[$item->name] = $item->description;
            }
        }
        ksort($permissions);

        return $permissions;
    }

    public function permissionsOf(string $role): array
    {
        return $this->childrenOf($role, array_keys($this->permissions()));
    }

    public function childRolesOf(string $role): array
    {
        return $this->childrenOf($role, array_keys($this->roles(null)));
    }

    public function assigneesOf(string $role): array
    {
        // The bundle reads assignments per user only: its table, in the workspace's data schema
        // (first after core in the session's search_path).
        /** @var list<string> $emails */
        $emails = $this->connection->fetchFirstColumn('SELECT user_id FROM auth_assignment WHERE item_name = ? ORDER BY user_id', [$role]);

        return $emails;
    }

    public function rolesContaining(string $role): array
    {
        $roles = array_keys($this->roles(null));
        $found = [];
        $queue = [$role];
        while ([] !== $queue) {
            foreach ($this->items->getParents(array_shift($queue)) as $parent) {
                if (\in_array($parent, $roles, true) && !\in_array($parent, $found, true) && $parent !== $role) {
                    $found[] = $parent;
                    $queue[] = $parent;
                }
            }
        }
        sort($found);

        return $found;
    }

    public function createRole(string $name, ?string $description, array $permissions, RoleAudience $audience = RoleAudience::Members): void
    {
        if (1 !== preg_match(self::ROLE_NAME, $name)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no role name: ROLE_ and capital letters, digits or underscores, 64 characters at most.', $name));
        }
        if (null !== $this->items->getItem($name)) {
            throw new \InvalidArgumentException(\sprintf('There is a "%s" already.', $name));
        }
        $this->assertPermissions($permissions, $audience);
        $this->transactions->run(function () use ($name, $description, $permissions, $audience): void {
            $this->rbac->addItem($name, AuthItemType::ROLE, $description);
            $this->saveAudience($name, $audience);
            foreach ($permissions as $permission) {
                $this->rbac->addChild($name, $permission);
            }
        });
    }

    public function setPermissions(string $role, array $permissions): void
    {
        $this->assertRole($role);
        $this->assertPermissions($permissions, $this->audienceOf($role));
        $held = $this->permissionsOf($role);
        foreach (array_diff($permissions, $held) as $permission) {
            $this->rbac->addChild($role, $permission);
        }
        foreach (array_diff($held, $permissions) as $permission) {
            $this->rbac->removeChild($role, $permission);
        }
        // A custom cell turned to deny: the conditions go with the permission.
        $this->policies->keepPermitted($role, $permissions);
    }

    public function setChildRoles(string $role, array $roles): void
    {
        $this->assertRole($role);
        // A role contains roles of its own audience only: a member's role is no way to a portal
        // role's records, nor the reverse.
        $audience = $this->audienceOf($role);
        $unknown = array_diff($roles, array_keys($this->roles($audience)));
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no role of this workspace. A role includes roles given to the same people only ("%s" is a %s role).', implode('", "', $unknown), $role, $audience->value));
        }
        $containing = [$role, ...$this->rolesContaining($role)];
        $circular = array_intersect($roles, $containing);
        if ([] !== $circular) {
            throw new \InvalidArgumentException(\sprintf('"%s" contains "%s" already: a role can\'t contain a role containing it.', implode('", "', $circular), $role));
        }
        $held = $this->childRolesOf($role);
        foreach (array_diff($roles, $held) as $child) {
            $this->rbac->addChild($role, $child);
        }
        foreach (array_diff($held, $roles) as $child) {
            $this->rbac->removeChild($role, $child);
        }
    }

    public function renameRole(string $role, string $name): void
    {
        $this->assertRole($role);
        if ($name === $role) {
            return;
        }
        if (1 !== preg_match(self::ROLE_NAME, $name)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no role name: ROLE_ and capital letters, digits or underscores, 64 characters at most.', $name));
        }
        if (null !== $this->items->getItem($name)) {
            throw new \InvalidArgumentException(\sprintf('There is a "%s" already.', $name));
        }
        $audience = $this->audienceOf($role);
        $this->transactions->run(function () use ($role, $name, $audience): void {
            // The bundle renames by a new item and the old one deleted: the old row goes with it
            // (its foreign key cascades), the new name gets its own.
            $this->rbac->renameItem($role, $name);
            $this->saveAudience($name, $audience);
            $this->policies->renameRole($role, $name);
            $this->events->dispatch(new RoleRenamed($role, $name));
        });
    }

    public function describeRole(string $role, ?string $description): void
    {
        $this->assertRole($role);
        $this->rbac->describeItem($role, $description);
    }

    public function deleteRole(string $role): void
    {
        $this->assertRole($role);
        $this->transactions->run(function () use ($role): void {
            $this->rbac->removeItem($role);
            $this->policies->removeRole($role);
            $this->events->dispatch(new RoleDeleted($role));
        });
    }

    /**
     * @param list<string> $among
     *
     * @return list<string>
     */
    private function childrenOf(string $role, array $among): array
    {
        $children = array_values(array_intersect($this->items->getChildren($role), $among));
        sort($children);

        return $children;
    }

    private function assertRole(string $role): void
    {
        if (!\array_key_exists($role, $this->roles(null))) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no role of this workspace.', $role));
        }
    }

    /**
     * @param list<string> $permissions
     */
    private function assertPermissions(array $permissions, RoleAudience $audience): void
    {
        $unknown = array_diff($permissions, array_keys($this->permissions()));
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no permission of this workspace.', implode('", "', $unknown)));
        }
        $refused = array_filter($permissions, static fn (string $permission): bool => !$audience->allows($permission));
        if ([] !== $refused) {
            throw new \InvalidArgumentException(\sprintf('A portal role gives records and fields only: "%s" is the back office\'s.', implode('", "', $refused)));
        }
    }

    /**
     * @return array<string, RoleAudience> by role, the roles that are not the members' only
     */
    private function audiences(): array
    {
        $audiences = [];
        // No workspace (the system console): no RBAC tables are read, and no role is there.
        if (!$this->workspace->isSelected()) {
            return $audiences;
        }
        foreach ($this->connection->fetchAllKeyValue('SELECT role, audience FROM '.self::AUDIENCES) as $role => $audience) {
            $audience = \is_string($audience) ? RoleAudience::tryFrom($audience) : null;
            if (null !== $audience) {
                $audiences[(string) $role] = $audience;
            }
        }

        return $audiences;
    }

    private function saveAudience(string $role, RoleAudience $audience): void
    {
        $this->connection->executeStatement('DELETE FROM '.self::AUDIENCES.' WHERE role = ?', [$role]);
        if (RoleAudience::Members !== $audience) {
            $this->connection->insert(self::AUDIENCES, ['role' => $role, 'audience' => $audience->value]);
        }
    }

    public function setRoles(string $email, array $roles): void
    {
        $audience = RoleAudience::of($email);
        $unknown = array_diff($roles, array_keys($this->roles($audience)));
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf(RoleAudience::Portal === $audience ? '"%s" is no portal role of this workspace.' : '"%s" is no role of this workspace.', implode('", "', $unknown)));
        }
        $held = $this->rolesOf($email);
        foreach (array_diff($roles, $held) as $role) {
            $this->rbac->assign($email, $role);
        }
        foreach (array_diff($held, $roles) as $role) {
            $this->rbac->revoke($email, $role);
        }
    }
}
