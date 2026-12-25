# Resetting a workspace

Asked on 2026-12-20: from the system console, empty a workspace (objects, object groups, roles,
permissions, forms, navigation, history, API keys…) and keep the workspace itself. A delicate
operation: it must be started knowingly. Approved the same day with every recommended option
below. One phase, branch `workspace_reset`.

## What goes, what stays

| Goes | Stays |
|---|---|
| The data schema `data_<id>`: records, link tables, tables loaded into it, roles, permissions, assignments, record policies (dropped and created again, empty) | `core.workspace`: slug, name, plan, status |
| Metadata: objects, fields, object groups, forms, views, navigation, translations, the schema change log | Its domain (`core.workspace_domain`) |
| Packages installed (`core.package_installation`, `core.package_item`) | Its package indexes (`core.package_source`) |
| Dashboards (`core.dashboard`, added on 2026-12-24; the members' own, `core.personal_dashboard` and `core.personal_dashboard_share`, on 2026-12-25) | |
| Workflows, their versions, runs, secrets and webhooks | Members (`core.workspace_membership`) and their sessions |
| The workspace's API keys (they act as a role) | Personal tokens and OAuth applications (they act as their member); the members' drafts of packages (`core.package_draft`, added with MCP's phase 3: a draft may be installed again after a reset) |
| Records' activity, imports, notifications | Settings and branding (`core.setting*`, the branding storage) |
| `core.file` rows and the workspace's directory in the record files' storage | Workflow usage (`core.workflow_usage`): a reset gives no quota back |
| Pending invitations, except those of a super admin (option 3) | The system admins' log, where the reset is written |

## Choices (the recommended options, approved)

1. Settings and branding are kept: they are the workspace's identity, not its content.
2. Whoever held `ROLE_SUPER_ADMIN` (members, and emails it was given to ahead of an invitation)
   gets it back; the other members stay members, with no role.
3. Pending invitations: kept for those super admins when they keep their assignments, with the
   roles they carry cleared (those roles are gone); the others are revoked.
4. `--reprovision` (a checkbox on the console, off by default) raises `workspace_created` again
   after the reset: the system admin's workflows run as for a new workspace (a starter package).
5. The default workspace may be reset (it is not deleted).

## Confirmation

- A summary first: objects, records, forms, views, roles, workflows, packages, files, API keys
  (the command always; the console page on request, `?contents=1`, asked on 2026-12-20 at review:
  it counts every record table).
- The slug typed back (`--confirm=<slug>` without a terminal), as `workspace:delete`.
- One line in the system admins' log (`workspace.reset`; the command's run through `#[SystemCommand]`).

## Design

- `WorkspaceAdministration::contents()` and `reset()` (`WorkspaceProvisioner`): the data part, in
  one transaction that locks the workspace's row (`SELECT … FOR UPDATE`: two resets wait for each
  other); the files' directory, the RBAC cache keys and the RBAC memos once it is committed
  (`TransactionRunner::whenDone()`). The metadata cache follows by itself: deleting metadata rows
  bumps `core.metadata_state` (its triggers).
- `App\Module\Admin\Application\WorkspaceReset`: reads the super admins and the invitations,
  calls `reset()`, runs `AccessSetupInterface::syncAll()` and gives the super admin role back, in
  one transaction with it; then revokes the other invitations; raises `WorkspaceCreated` when asked.
- `workspace:reset` (Admin module, `UI/Console`) and the console's section, both through it.
