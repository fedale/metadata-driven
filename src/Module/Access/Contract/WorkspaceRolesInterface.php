<?php

declare(strict_types=1);

namespace App\Module\Access\Contract;

/**
 * The roles of the current workspace (its RBAC tables), and who holds them: for the members page
 * and the portal's. Members are named by their email, as the RBAC assignments are; portal
 * identities by "portal:<uuid>".
 *
 * Each role has an audience (RoleAudience), set when it's made: the members' roles are what
 * every caller that asks for roles() meets, the portal's are asked for by name.
 */
interface WorkspaceRolesInterface
{
    /**
     * @param RoleAudience|null $audience whose roles; null for every role of the workspace
     *
     * @return array<string, string|null> role name => description, by name
     */
    public function roles(?RoleAudience $audience = RoleAudience::Members): array;

    /**
     * @throws \InvalidArgumentException no such role
     */
    public function audienceOf(string $role): RoleAudience;

    /**
     * @return list<string> the roles of the user's audience assigned to them directly, by name
     */
    public function rolesOf(string $email): array;

    /**
     * @return list<string> every item assigned to the user directly in the workspace, roles and
     *                      permissions (rbac:assign), by name
     */
    public function assignmentsOf(string $email): array;

    /**
     * Gives the user exactly these roles of the workspace, assigning and revoking what differs.
     * Permissions assigned directly (rbac:assign) are left alone.
     *
     * @param list<string> $roles of the user's audience (RoleAudience::of())
     *
     * @throws \InvalidArgumentException a name that is no role of the workspace, or of another audience
     */
    public function setRoles(string $email, array $roles): void;

    /**
     * Takes away everything assigned to the user directly in the workspace, roles and permissions.
     */
    public function revokeAll(string $email): void;

    /**
     * Moves everything assigned to the user directly in the workspace, roles and permissions, to
     * their new email: the account's address changed.
     */
    public function moveAssignments(string $email, string $newEmail): void;

    /**
     * @return array<string, string|null> permission name => description, by name
     */
    public function permissions(): array;

    /**
     * @return list<string> the permissions the role gives directly, by name
     */
    public function permissionsOf(string $role): array;

    /**
     * @return list<string> the roles the role contains (the hierarchy: the roles page, rbac:child:add), by name
     */
    public function childRolesOf(string $role): array;

    /**
     * Everyone the role is assigned to directly, members or not (a member removed keeps their
     * assignments; an email may get one ahead of its account).
     *
     * @return list<string> emails, sorted
     */
    public function assigneesOf(string $role): array;

    /**
     * @return list<string> the roles containing the role, directly or through others, by name
     */
    public function rolesContaining(string $role): array;

    /**
     * @param list<string> $permissions
     *
     * @throws \InvalidArgumentException a malformed or taken name, an unknown permission, or one the audience may not have
     */
    public function createRole(string $name, ?string $description, array $permissions, RoleAudience $audience = RoleAudience::Members): void;

    /**
     * Gives the role exactly these permissions; the roles it contains are left alone.
     *
     * @param list<string> $permissions
     *
     * @throws \InvalidArgumentException no such role, an unknown permission, or one its audience may not have
     */
    public function setPermissions(string $role, array $permissions): void;

    /**
     * Gives the role exactly these child roles (the hierarchy); its permissions are left alone.
     *
     * @param list<string> $roles
     *
     * @throws \InvalidArgumentException no such role, a child that is no role or one of another
     *                                   audience, or a child that contains the role (a circle)
     */
    public function setChildRoles(string $role, array $roles): void;

    /**
     * A new name, keeping its permissions, child roles, the roles containing it and its members.
     *
     * @throws \InvalidArgumentException no such role, a malformed or taken name
     */
    public function renameRole(string $role, string $name): void;

    /**
     * @throws \InvalidArgumentException no such role
     */
    public function describeRole(string $role, ?string $description): void;

    /**
     * @throws \InvalidArgumentException no such role
     */
    public function deleteRole(string $role): void;
}
