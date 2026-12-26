# Uninstalling a package

Asked on 2026-12-26, trying `fedale/vehicles`: an installed package can't be removed. Today the only
ways out are `workspace:reset`, which empties the whole workspace, or archiving and purging every
object by hand, in the right order. **Status: approved the same day with every
recommended choice below; phases 1 and 2 merged into `main` on 2026-12-26.**

## What it does

Removes an installed package from a workspace: everything it created, the records of its objects
included, in one transaction. All of it goes or none does. Installing the package again then works
as the first time.

Archiving would not do: an archived object keeps its name, and the install refuses a name taken by
one (`package.install.archived_object_taken`).

## What goes, what stays

"The package's" means recorded in `core.package_item` **and** present in the installation's
snapshot. The first alone is not enough: exporting a package from the workspace that has it records
the user's own additions under its name too.

| Goes | Stays |
|---|---|
| Its objects: tables, link tables, **every record, the user's own included**, fields the user added to them, views, translations, permissions, activity, portal identities | The objects of the packages it required |
| Its forms and `{t:name}` texts | Texts a form or view that stays still uses |
| Its workflows, with their versions and runs | Runs of other workflows |
| Its dashboards and navigation sections | The user's items in a deleted section: an object goes back under "Other" |
| Its roles nobody changed, with their assignments | Its roles the user changed: left to the workspace, as an upgrade leaves the ones it drops |
| `core.package_installation` and its `core.package_item` rows | The indexes; the files of purged records, until `metadata:files:gc` |

## When it is refused

Every reason is listed at once, each naming what to change first:

- another **installed package requires it**: uninstall that one first;
- something that stays **uses one of its objects**: a relation, many-to-many or rollup of another
  object (an archived one included: its foreign key needs the table), a form, an active workflow, a
  dashboard;
- one of its **workflows has a run waiting** (choice 5).

`MetadataUsages` finds most of these uses today, one object at a time. Two gaps:

- it must leave out the uses that come from the package itself;
- it does not look at the members' **personal dashboards**. They don't block (an admin can't edit
  them, and their owner may be away): the preview counts them, and their tiles read "Not available
  to you", as for any archived object.

## Before it starts

A preview, which changes nothing, shows:

- each object with its records: how many the package brought, how many the user added or changed.
  `SeedFingerprints` already tells them apart for the upgrades;
- the fields the user added to its objects;
- the roles that go and how many members lose them; the roles that stay;
- the workflows, dashboards and sections that go; the personal dashboards affected;
- the required packages nothing else needs afterwards. They stay: they are only named.

Then the package's name is typed back, as `workspace:reset` asks for the slug. A line says there is no
way back other than a database backup.

## Choices (the recommended ones, approved)

| # | Question | Recommended | Alternative |
|---|---|---|---|
| 1 | Records the user added or changed | They go, counted in the preview and confirmed by typing the name | Refuse while there are any: safer, but a package in use could never be removed |
| 2 | Where | The admin and the console | The console only, as `metadata:purge`, which the admin leaves out on purpose |
| 3 | Who, in the admin | The workspace's super admins only: installing adds, this destroys | Whoever holds `admin.metadata`, who can install |
| 4 | Keeping the content and forgetting the package ("detach") | Not now: nobody asked, and the package could not be installed again beside it | A second button |
| 5 | A waiting run of its workflows | Refuse, naming the runs | Delete it with the workflow, as deleting a workflow by hand does |

Choices 1 to 3 change what is built; 4 and 5 can be changed later at little cost.

## Design

- **`PackageUninstaller`** (Package, Application): `preview(name): UninstallPreview` and
  `uninstall(name): UninstallReport`, which computes the preview again inside its transaction and
  refuses with `UninstallRefused`. What the user confirmed may have changed since: the form carries a
  fingerprint of the preview (items and record counts), and a different one shows the preview again.
- **Order**, each step freeing the next:
  1. navigation sections, dashboards;
  2. workflows: deactivated, then deleted;
  3. forms;
  4. the roles nobody changed;
  5. the objects, all together (`purgeObjects()`), whatever points at whatever among them; then
     the texts nothing places any more;
  6. the installation and its items.
- **New in the contracts**: `PackagedWorkflowsInterface::delete()`, and whether a workflow has waiting
  runs. `WorkflowManager::delete()` exists. Objects, forms, dashboards, sections and roles already have
  what is needed in theirs.
- **Purging goes through `MetadataManagerInterface::purgeObject()`**, not SQL of its own: its events
  already drop the table, the permissions, the policies, the activity and the portal identities.
- **While it runs**, what the installs have: `LongRequest`, `OperationMonitor`, the dialog with its
  details and **Cancel** (everything is rolled back). Dropping tables is quick; counting changed
  records reads every one, so the preview is the slow part of a large package.
- **Concurrency**: dropping a table waits for whoever is using it and makes others wait. A
  `lock_timeout` ends it with a clear refusal rather than holding the pages of the workspace.

## Phases

1. **Uninstalling, from the console**: `PackageUninstaller`, the contract's additions,
   `metadata:package:uninstall <name> [--dry-run] [--confirm=<name>]`. Tests: install, uninstall,
   install again; every refusal; objects pointing at each other; a role changed; a user's field, record
   and object; an item only exported; a failure halfway leaves everything.
2. **In the admin**: **Uninstall…** on **Packages › Installed**, the preview page, the name typed back,
   the dialog. Tried in a browser with `fedale/vehicles` (18,770 records) and `fedale/registration`,
   which requires `fedale/geo-italy`.

Each phase ships with its documentation: `packages.md`, `admin.md`, `console.md`, `lifecycle.md`,
`CHANGELOG.md`, `status.md`. No migration is expected.

### Phase 1 as delivered

- The preview goes through the uninstall but for the tables, then rolls it back, as an install's trial:
  once the package's own forms, workflows and dashboards are gone, whatever still uses its objects is
  what stays. No table is locked by it.
- The objects are purged together, by a new `MetadataManagerInterface::purgeObjects()`, rather than untied by
  purging the fields between them first: a relation can be held by a formula, a view, a unique set.
- Refused too: an active workflow of the workspace calling one of the package's.
- `UninstallReport` is what both the preview and the uninstall return. The fingerprint of the preview
  comes with the admin's form, in phase 2.

### Phase 2 as delivered

- `/admin/packages/uninstall?package=vendor/name`, linked from **Installed** for whoever holds the super admin role. The
  form carries `UninstallReport::fingerprint()`; a different one shows the list again (`PreviewOutdated`).
- The dialog, its details and **Cancel** are the installs' (`OperationMonitor`, two phases of its own). It is
  listened to until just before the commit: dropped tables come back with the rest.

## Left out

- Uninstalling the required packages along with it: named in the preview, one more click each.
- An undo: the data is gone. A CSV export of the user's records beforehand is the grid's **Export**.
- An MCP tool: an assistant should not delete data on its own.
