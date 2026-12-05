# Plan: the audit timeline of records

Status: **approved** on 2026-12-05, every decision on its recommended option (the first one);
phase 0 merged into `main` on 2026-12-05, phase 1 merged the same day, phase 2 merged the same day, phase 3 merged the same day: the plan is complete. The table is `core.record_activity` (the user's name), the code's names
follow it: `RecordActivity*`, `app.record_activity.keep_days`, `record-activity:gc`.

## Goal

Whoever reads a record sees what happened to it: who created it, who changed which field from
what to what and when, through which path (a form, an import, a workflow, a package), who deleted
it. An admin finds the changes of the whole workspace, by object, by person, by time. Nothing a
user may not read is shown through the history: the field restrictions of
[field-permissions-plan.md](field-permissions-plan.md) hold for the past values too.

## What exists

- **Every write goes through `RecordManager`** (`create()`, `update()`, `delete()`), and so do the
  import (`RecordImporter`), the workflows' steps, the seeds of a package (`SeedWriter`) and the
  upgrades' migration steps. Two writes bypass it, inside `delete()`: a relation's `set_null`
  (`RecordStore::clearReferences()`, one statement for every record pointing at the deleted one)
  and the unlinking of many-to-many rows.
- **`RecordWritten`** (Record contract) carries the record before and after and the fields
  changed, once the transaction committed. It is **not raised** for a workflow's write without
  `emit_events`, for a package's seeds and upgrades (`RecordEventScope::withoutEvents()`), and an
  after-listener sees only what committed. An audit built on it would miss those writes.
- **`RecordWriteOrigin`**: the workflow run a write comes from (its id and depth), when it does.
  The user is the security token's (no one in a command, in the worker, in a package install).
- **Logs that exist**: the workflow runs (`core.workflow_run`, their steps' inputs and outputs,
  for `admin.workflows`), the system admins' log (`core.system_admin_log`, the console's actions),
  the schema change log (`core.schema_change_log`, the DDL of the metadata). None records a
  record's values.
- **Storage**: the records of a workspace in its own schema, the tables shared by the workspaces
  in `core` with a `workspace_id` set by a trigger and read through row-level security (as
  `core.notification`).
- **Values**: a password is never read back (hashed); a file field holds file ids; a many-to-many
  field, junction rows; formulas and rollups are computed on read, not stored.

## Decisions

1. **What is recorded.**
   - **Every write of a record, from every path, inside `RecordManager`** (recommended): a
     create, an update with the fields it changed, a delete, the many-to-many links added and
     removed, the transitions taken; whatever the event scope says, so that a workflow's quiet
     write, an import and a package's seeds are in it too. The `set_null` of a deletion and the
     unlinking record a change on each record affected ("cleared because Acme was deleted").
   - On `RecordWritten`: simpler, but blind to the writes above, and a workflow could change a
     salary unseen.
2. **Where it is kept.**
   - **One table, `core.record_activity`, written in the transaction of the write** (recommended):
     a row per record written (workspace, object, record id, action, when, who, through what,
     the changes as JSON, see "The table" below), under row-level security like the other shared
     tables. A rolled-back write leaves no line; a committed one always has its line. The object
     and the fields by name, as they were then, and by id, so that a rename keeps the history
     together.
   - A Monolog channel and a file, as the system admins' log: no query by record, and a line
     for a write that was rolled back.
   - A history table per object, in the workspace's schema: as many tables to migrate as objects.
3. **Which values.**
   - **The fields that changed, before and after** (recommended): a password only as "changed",
     never a value; a file field by its files' names; a many-to-many field as the ids added and
     removed, shown by their labels; formulas and rollups not at all (computed, they follow their
     sources). A create records its values; a delete records nothing but the delete (the record
     stays in the table, soft deleted).
   - The whole record after each write: simple to show, heavy (every field of every write).
4. **Who sees a record's history.**
   - **Whoever may read the record, as they may read it now** (recommended): a change's fields
     they may not read (restricted for reading today, whatever they were then) are left out, and
     a change that touched only those is left out whole, so that even its time tells nothing. The
     relations' labels follow the related object's read right, as in the grid (phase 0 of the
     field-permissions plan).
   - Only the admins: safer, but the users lose the main use (who changed this order?).
5. **Who is "who".**
   - **The person and the path** (recommended): the user's email (no foreign key: a deleted
     account's lines stay readable, as in the system admins' log), and the path, one of form,
     import (its job, when in the background), workflow (its run and name: the user it acted as,
     or the role of an `act_as` step), package (its name and version), command, or system. A
     write by no one names its path alone.
   - The user only: a workflow's or a package's change then looks like the user's, or like no
     one's.
6. **Where it is shown.**
   - **A History panel on the record's page, and a workspace-wide page for the admins**
     (recommended): the record's changes newest first, paged, each with who, when, the path and
     the fields' old and new values as the grid shows them (an option's label, a date in the
     user's format). `/admin/history`, behind a new `admin.history` permission, lists the
     workspace's changes with filters (object, person, path, time) and opens each record's;
     `record:history <object> <id>` prints one record's for the console.
   - The record's panel only: no way to answer "what did this import change?" or "what did Bob
     do yesterday?".
7. **How long it is kept.**
   - **`app.record_activity.keep_days`, 365 by default, and `record-activity:gc`** scheduled by cron as
     the other `*:gc` commands (recommended). A workspace deleted takes its lines with it; an
     object purged (`metadata:purge`) takes its own.
   - Forever: the table grows with every write; a law asking to forget a person's data needs a
     way to delete it anyway.
8. **What it does not record.**
   - **Who read what** (recommended to leave out): a different mechanism (every page, every
     export, every API call), noted already as a follow-up of the field-permissions plan.
   - Changes of the metadata (objects, fields, views): the schema change log and, for system
     admins, their log hold them; a workspace admin's changes of the model could be a follow-up.
   - Notes, comments or tasks on a record (Twenty's timeline has them): a feature of its own.

## The table

```sql
CREATE TABLE core.record_activity (
    id UUID NOT NULL,                          -- UUID v7: ordered by time
    workspace_id UUID NOT NULL,                -- set by core.set_workspace_id()
    object_id UUID NOT NULL,                   -- survives a rename of the object
    object_name VARCHAR(50) NOT NULL,          -- its name when written
    record_id TEXT NOT NULL,                   -- a UUID or an integer key, as core.workflow_run
    action VARCHAR(10) NOT NULL,               -- create | update | delete
    changed_at TIMESTAMP(6) WITHOUT TIME ZONE NOT NULL,
    actor VARCHAR(180) DEFAULT NULL,           -- the user's email; NULL: no one signed in
    path VARCHAR(20) NOT NULL,                 -- form | import | workflow | package | command | system | cascade
    path_ref VARCHAR(200) DEFAULT NULL,        -- the run, the import job, the package...
    path_label VARCHAR(200) DEFAULT NULL,      -- its name, as it was then
    changes JSONB NOT NULL,
    PRIMARY KEY (id)
);
-- By record (the History panel), by time (the admins' page, the gc), by person.
CREATE INDEX ... (workspace_id, object_id, record_id, changed_at DESC);
CREATE INDEX ... (workspace_id, changed_at DESC);
CREATE INDEX ... (workspace_id, actor, changed_at DESC);
-- The workspace's foreign key ON DELETE CASCADE, the trigger, ENABLE and FORCE row-level
-- security, the workspace_isolation policy: as core.notification.
```

No other foreign key: a record, an object, a field or a user deleted leaves its lines readable.

`changes` is a list, in the object's field order, of one entry per field written:

- `{"field": "<field id>", "name": "salary", "old": 1000, "new": 1200}`: the values as stored
  (an option's key, a date as `Y-m-d`, a relation's id), their labels resolved when shown; a
  create has no `old`.
- A password: `{"field": ..., "name": "password", "changed": true}`, never a value.
- A file field: `old` and `new` as `{"id": ..., "name": ...}`, a list of them with several files;
  the names as they were then.
- A many-to-many field: `{"field": ..., "name": "tags", "added": [ids], "removed": [ids]}`. One
  going through a junction object names the junction's records; each of those has its own lines.
- Formulas and rollups: never (computed).
- A delete: an empty list.
- A transition (phase 1): `{"transition": "hire"}` next to the status field's entry.

## Not part of this plan

- Undoing a change from the history (restoring an old value, bringing a deleted record back).
- Exporting the history, or sending it outside (a SIEM).
- A tamper-proof log (signed or chained lines): the table is append-only for the app, not for
  whoever holds the database.

## Phases

### Phase 0: the table and the capture

- **Migration**: `core.record_activity` (see "The table"), its indexes, the trigger and the
  policy of the shared tables.
- **Record**: a `RecordActivityLog` port (Record Domain), `DbalRecordActivityLog`;
  `RecordManager` records create, update (the fields that changed, the links added and
  removed), delete; a password as changed, files by name; the user from the token. The path,
  coarse until phase 1: workflow (the run's id) when the event scope names a run, package when
  it is a package's write, form when someone is signed in, system otherwise.
- **Retention**: `app.record_activity.keep_days`, `record-activity:gc`.
- **Tests**: each write, from a user and from no one; a rolled-back write leaves no line.

### Phase 1: every path

- The workflows (`RecordWriteOrigin`: the run, its workflow, the user or the `act_as` role), the
  import (its job), a package's seeds and upgrades (its name and version), the commands.
- The writes inside a delete: each record a `set_null` cleared, each record a link removal
  touched, named by the deleted record.
- The transitions taken (their name, next to the status's change).
- An object purged (`metadata:purge`) takes its lines with it.
- **Tests**: each path's line.

As built: `RecordActivityScopeInterface::within(RecordActivitySource, ...)` (Record contract)
names the path of an operation's writes; the innermost source wins, and one naming no actor
takes the outer one's.

| Path | `path_ref` | `path_label` | `actor` |
|---|---|---|---|
| workflow | the run's id | the workflow's name, `Name (ROLE_X)` for an `act_as` step | whoever triggered it |
| import | the background job's id (none for one in the page or the console) | the file's name | whoever imports |
| package | the package's name | `acme/shop 1.0.0` | whoever installs or upgrades |
| command | — | the command's name (a console listener) | — |
| cascade | `<object>:<id>` of the record deleted | its label before the delete | the delete's |
| form, system | — | — | the user signed in; none |

A cascade's records: a relation emptied (`set_null`) is an update from the deleted id to
nothing; a link removed, an update removing it; a record deleted with it (`cascade`), a delete.
A transition adds `"transition": "<name>"` to the status field's entry.

### Phase 2: the record's History

- A History panel on the record's page (`/o/<object>/<id>/edit`), paged, the changes newest
  first, filtered by the reader's field rights (decision 4), the values as the grid formats
  them, the relations' labels behind their object's right.
- **Tests**: a reader with and without a restricted field's read permission, a related object
  they may not read. Docs: a guide of its own, history.md (linked from README.md), access.md.

As built: `RecordHistory` (Record Application) reads a page and filters it; `GET
/o/<object>/<id>/history` (`record_history`) renders it in a Turbo frame,
`record-history-<offset>`, which the record's page loads lazily and each page's **Older
changes** link extends with the next one. The offset counts the lines read, those left out
included, so a page may read past more than 20 lines. A create or a delete is shown even when
none of its fields is readable (that the record exists is no secret to its reader); an update
only with a field left.

### Phase 3: the workspace's history and the console

- `admin.history` (`Permissions`, the roles page); `/admin/history`, a gridview data source over
  `core.record_activity` with its filters, each line linking to its record's history; the same
  filtering of fields per reader.
- `record:history <object> <id>`.
- **Tests**: the page with and without the permission, each filter. Docs: admin.md, console.md,
  this plan and status.md.

As built: `ActivityGridSource` (Record Application), `DbalActivityGridSource` leaves out in the
query what the reader may not read (the objects, and the updates whose fields are all
unreadable), so the counts and the pages hold; `RecordActivityAdminController`
(`admin_history`); `record:history` prints through `RecordHistory`, as no one (every field).
With it, a fix of phase 2 found by a security review: a cascade's label (the record deleted)
is shown only to whoever may read its object (`RecordHistory::pathLabel()`), on the panel and on
the page. Existing workspaces get `admin.history` from `access:sync`.

Each phase on its own branch, with its tests and its docs.
