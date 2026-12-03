<?php

declare(strict_types=1);

namespace App\Shared\SystemLog;

use App\Shared\Workspace\Workspace;

/**
 * The system admins' log: every action taken on the system console or by a system command,
 * with who took it, from where, on which workspace, and how it ended.
 *
 * A port of the shared kernel so that every module records its console actions the same way;
 * the implementation fills in the actor and the source (the signed-in system admin and the
 * request's address, or "cli" and the shell's user) and writes on Monolog's `system_admin`
 * channel. See docs/internal/system-admin-log-plan.md.
 */
interface SystemAdminLog
{
    /**
     * @param string               $action    a stable, dotted id: "workspace.renamed", "member.removed"
     * @param Workspace|null       $workspace the workspace acted on, null for a system-wide action
     * @param array<string, mixed> $subject   what was acted on besides the workspace: an email, an index's name
     * @param array<string, mixed> $details   what helps reading the line: the new name, the plan
     */
    public function record(
        string $action,
        ?Workspace $workspace = null,
        array $subject = [],
        SystemAdminOutcome $outcome = SystemAdminOutcome::Done,
        array $details = [],
    ): void;
}
