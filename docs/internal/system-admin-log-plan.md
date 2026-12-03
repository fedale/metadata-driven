# Plan: the system admins' log

Status: **done** on 2026-12-03; approved with the recommended option of every decision (the first one
of each, "Decisions" below). Phase 0 (Monolog and the port) done on branch `system_admin_log`:
`symfony/monolog-bundle` 4.1, the `system_admin` channel (a rotated JSON file in dev and prod, a
`test` handler in the tests, `monolog.handler.system_admin`), `LOG_TARGET` for the production
log; the `SystemAdminLog` port and `SystemAdminOutcome` in `App\Shared\SystemLog`,
`MonologSystemAdminLog` in Shared Infrastructure; the console's actions and the package indexes
recorded through it, under dotted ids (`workspace.renamed`, `member.removed`, `index.added`…).
No migration. Merged into `main` on 2026-12-03.

Phase 1 (the table and the console's page) done on branch `system_admin_log_page`:
`core.system_admin_log` (migration `Version20261203100000`; run `make db` and `make db-test`),
with the workspace's slug kept next to its id and no foreign key, so a deleted workspace's lines
stay readable; `SystemAdminLogTable` and `SystemAdminLogTableHandler` (Shared Infrastructure),
behind a `whatfailuregroup` in dev and prod (a database that refuses a line never fails the
action; the file has it), direct in the tests; `/console/log` (`ConsoleLogController`, Admin UI,
on `SystemAdminLogSource`, implemented by `DbalSystemAdminLogSource` in Admin Infrastructure, a
gridview data source) with **Its log** on a workspace's page; `system-log:gc` and
`app.system_log.keep_days`. Two departures from the plan: the handler writes on the application's
connection, not one of its own: a line saying an action was done must go with a rollback that
undoes it, refusals are recorded after their rollback, and a second connection would hide the
lines from the tests' transaction (DAMA); and `system-log:gc` is scheduled by cron, as the other
`*:gc` commands, not by the Scheduler. Merged into `main` on 2026-12-03.

Phase 2 (everything else) done on branch `system_admin_log_coverage`: the console's settings
(`settings.system_changed`, each preference's old and new value), the stored settings
(`setting.*`, old and new value), its workflows (`workflow.*`, through a `recorded()` hook of
`AbstractWorkflowController` that only `ConsoleWorkflowController` fills, its log given by a
`#[Required]` setter, the parent's constructor being the workspaces' pages' too), the refusals of
`ConsoleController` with their reason, a failed invitation email, the console's sign-ins
(`ConsoleSignInListener`: `console.signed_in`, accepted or refused, `twoFactorPending` when a code
is still due); the commands marked `#[SystemCommand]` (`App\Shared\SystemLog`), recorded by
`SystemCommandListener` on `ConsoleEvents::TERMINATE` as `command.<name>`, their outcome from the
exit code. Secrets: `SecretValue` masks a value whose setting's name (or input's name) says
secret, password, token, API key, private key or credential. No migration. The plan is complete.

## Goal

Every action a system admin takes is recorded, with who, what, on which workspace or account,
when, from where, and how it ended, and the system admins can read the record on the console.
Earlier plans left this for later: the console's actions logged "through the framework's PSR
logger, Monolog not being installed (adding it is the user's call)" (tenant-admin-ui-plan.md),
and the user's call was Monolog.

## What exists

- Monolog isn't installed: `LoggerInterface` is Symfony's minimal logger, which writes to
  `stderr` and keeps nothing.
- `ConsoleController::log()` and `ConsoleIndexController` call `$logger->notice('System admin
  {admin} …')` for the workspace actions and the shared indexes. Nothing for the console's
  settings, its workflows, the stored settings, or the commands.
- The commands with system effects (`workspace:*`, `system:admin`, `user:deactivate|activate|delete`,
  `setting:*`, `preferences:set`, `branding:*`, `system:package:repo`) log nothing.

## Decisions

Each with the recommended option first.

1. **Where the log is kept.**
   - **Monolog, a `system_admin` channel with two handlers** (recommended): a database handler
     writing to `core.system_admin_log`, which the console reads, and a JSON file
     (`var/log/system_admin.log`, rotated daily) for shipping the lines to an external tool.
   - The file only: what the user asked for, but the console can't search it, and a container's
     file is gone with the container.
   - The table only: no Monolog. Loses the shipping, and the rest of the application still logs
     nowhere.
2. **What is recorded.**
   - **Every change made on the console or by a system command, and the console's sign-ins**
     (recommended): successful and refused, with the reason for a refusal.
   - Changes only: a guessed password on the console would leave no trace.
3. **A command run from the shell.** It has no signed-in user.
   - **Recorded as `cli`, with the operating system's user and the host** (recommended).
   - Not recorded: the shell is the operator's own business. Simpler, but a deactivation would
     leave no trace when made from the shell.
4. **What a setting change records.**
   - **The key, the scope, the old and the new value** (recommended), except a value marked
     secret (the TOTP key, the workflow secrets' key), recorded as `***`.
   - The key and the scope only.
5. **How long it's kept.**
   - **One year** (recommended), `system-log:gc` on the scheduler; `app.system_log.keep_days`.
   - For ever.
6. **Who reads it.** Every system admin (recommended); the log has no permission of its own,
   since the console has none either.

Once on, the rest of the application logs through Monolog too (`main` channel: a rotated file
in production, `stderr` in a container through `LOG_TARGET`).

## Not part of this plan

- An audit trail of the records (who changed which record): the roadmap's audit/timeline, with
  field-level permissions.
- What a workspace's own admins do (`/admin/…`): a workspace's activity log is a feature of its
  own, for its admins.
- Making the table tamper-proof: the application only inserts and deletes past the retention;
  a stricter set-up (a database role with `INSERT` only, an external copy) is the operator's.

## Phases

### Phase 0: Monolog and the port

- `composer require symfony/monolog-bundle`; `config/packages/monolog.yaml` with `main` and
  `system_admin` channels per environment (the tests keep nothing).
- `SystemAdminLog` port in `App\Shared\…` (`record(string $action, array $subject, string
  $outcome, array $details = [])`), the actor and the source (IP, user agent, or `cli`) filled in
  from the request or the shell; its implementation writes on the `system_admin` channel.
- The existing `logger->notice()` calls go through it, with no change visible yet.

### Phase 1: the table and the console's page

- Migration: `core.system_admin_log (id, at, actor, source, action, workspace_id NULL, subject
  JSONB, outcome, details JSONB)`, an index on `at` and on `workspace_id`.
- A Monolog handler writing to it, on its own DBAL connection settings, so a rolled-back
  transaction doesn't erase the line of a refused action.
- `/console/log`: a gridview grid (when, who, action, workspace, outcome) with filters on each,
  the details in a row's detail. A workspace's console page links to its lines.
- `system-log:gc` and its schedule.

### Phase 2: everything else

- The console's settings, its workflows, the stored settings, the shared indexes, the sign-ins
  (successful and refused) to the console.
- The commands of decision 3, through one listener on `ConsoleEvents::TERMINATE` for the
  commands tagged as system commands, so a new command opts in with an attribute.
- The settings' old and new values (decision 4).

Each phase on its own branch, with its tests (a fake handler asserting the lines; the grid's
filters; a refused action logged once even when its transaction rolls back) and its docs:
console.md, a new section in admin.md for the operators (where the file is, how to ship it),
status.md.
