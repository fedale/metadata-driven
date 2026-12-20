<?php

declare(strict_types=1);

namespace App\Shared\Workspace;

/**
 * Creates and manages workspaces, as the system: the system console and the workspace:*
 * commands.
 */
interface WorkspaceAdministration
{
    /**
     * @throws \InvalidArgumentException a slug that is malformed, reserved or taken
     */
    public function create(string $slug, string $name): Workspace;

    /**
     * Changes the name the workspace shows (its pages, its emails). Its slug, so its address,
     * stays: links, invitations and webhooks keep working.
     *
     * @throws \InvalidArgumentException a name that is empty or longer than 255 characters
     */
    public function rename(Workspace $workspace, string $name): void;

    public function suspend(Workspace $workspace): void;

    public function resume(Workspace $workspace): void;

    /**
     * Puts the workspace on a plan of Plans.
     *
     * @throws \InvalidArgumentException no such plan
     */
    public function assignPlan(Workspace $workspace, string $plan): void;

    /**
     * Irreversible: its records, roles, definitions, members and files.
     */
    public function delete(Workspace $workspace): void;

    /**
     * What reset() would empty, counted.
     */
    public function contents(Workspace $workspace): WorkspaceContents;

    /**
     * Irreversible: empties the workspace and keeps it (docs/internal/workspace-reset-plan.md).
     * Its records, roles, permissions, metadata, packages, workflows, API keys, files and their
     * history go; its row, domain, members, settings, package indexes and personal tokens stay.
     * Its pending invitations stay, with no roles. It comes back as a new workspace does, with no
     * permissions: access:sync is the caller's next step, in the caller's transaction if it opened
     * one.
     */
    public function reset(Workspace $workspace): void;

    /**
     * @return list<array{workspace: Workspace, members: int, objects: int}> by slug
     */
    public function overview(): array;
}
