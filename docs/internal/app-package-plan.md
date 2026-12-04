# Plan: an app in a package — roles and navigation

Status: **done** (2026-12-04). Approved on 2026-12-04 with the recommended option of every
decision (the first one of each, "Decisions" below); its four phases merged into `main` the same
day, `fedale/registration` 1.1.0 and 1.2.0 published in the catalog as the example.

Phase 0 (the format) done on branch `role_navigation_kinds` of `metadata-driven-package-format`:
`DocumentKind::Role` (`roles/`) and `DocumentKind::Navigation` (`navigation/`), `role.json` and
`navigation.json`; `PackageChecker` resolves their ids (in the package and the ones it requires),
refuses an object twice in a role, a workflow that isn't manual, a role including itself or
roles in a circle, an item twice in the navigation, a form view, a hidden object in a section
or of another package; `ItemStates` gives each role and each section an item (a section's
position included, `hidden:navigation` for the hidden objects), `PackageIds` maps
`navigation.<name>` translations to the section's id; `VersionCheck`: a role's rename and removal
need a major, its rights a minor, its label a patch; the navigation is shown only, any change in
a patch. Released as 2.10.0. No administration right can be named, so none needs refusing.

Phase 1 (roles in the app) done on branch `package_roles` of `metadata-driven`:
`ItemKind::Role`, its local id the role's name (`core.package_item.local_id` a VARCHAR now, the
RBAC keys a role by name); `PackageRoles` creates a role, brings it to a new version and reads it
back, only what a package can say compared (rights on the package's and its requirements'
objects and workflows, their roles as children): what an admin added beyond that is kept. The
label goes into the RBAC description, followed by " — " and the description. Install after the
workflows, their run permission made at once (`ensurePermission`); upgrade three-way, a dropped
role detached; a role an admin renamed by hand is no longer recognised as the package's.
`WorkspaceRoles` gained `setChildRoles()`, `renameRole()` and `describeRole()`, the last on
`RbacManagerInterface::describeItem()` of fedale/rbac-bundle (to be released as 1.3.0). A package
carrying a `Navigation` is refused until phase 3.

**Deviation**: the export takes the roles to export by name (`--role`, and a list on the export
page) rather than every role whose permissions fall within the export: a role with no permission
(the super admin role) would fall within any export, and which roles go along is the author's
choice. A role giving a right the export can't carry refuses the export, named.

Phase 2 (the workspace's navigation) done on branch `workspace_navigation`: three workspace
tables with row-level security (`metadata_navigation_section`, `metadata_navigation_item`,
`metadata_navigation_hidden`), kept out of the ORM; an item holds exactly one of `object_id`,
`form_id`, `view_id`, each a foreign key deleting the item with its target, and a target is in
the navigation once. Hidden objects are a table of their own rather than items with a flag.
`WorkspaceNavigationInterface` (Metadata contract; `$localizedNavigation` translates the labels,
`navigation.<name>`, listed on the translations page); `/admin/navigation` with plain forms, no
JavaScript; the home page (`HomePage`) grouped by section, then **Other**, then the forms in no
section. A section's name is fixed once created (its translations are keyed by it).

Phase 3 (navigation in a package) done on branch `package_navigation`: `ItemKind::Section`, its
local id the section's id; `PackageNavigation` creates a section, brings it to a new version and
reads it back. Install after the forms (a name taken refused before anything changes); upgrade
three-way per section, a section's place relative to the package's other sections (the
workspace's own stay between them), an item an admin moved to a section of their own left there,
an item no id names left after the package's, a dropped section deleted; the hidden objects
compared as one item. An upgrade may rename a section (the name is fixed in the admin page
only): `WorkspaceNavigationInterface::renameSection()` moves its translations along.

**Deviation**: as for the roles, the export takes the sections by name (`--section`, and a list on
the export page), not every section over the exported items: which sections go along is the
author's choice. A section listing something the export can't carry, or nothing, refuses the
export, named. The hidden objects go along with the sections only (the document needs one).

## Goal

A package is already a data application (objects, fields, views, forms, translations, seeds,
workflows, packages it requires), but not an app: once installed, a workspace admin still has to
build its roles by hand, and its objects land in the home page's flat list with every other
object. This plan covers points (b) and (c) of status.md's "An app in a package": the package
ships **its roles** and **its navigation**, both installed, upgraded and exported as its other
items. Point (a) (packages requiring packages) and point (d) (computed fields, workflows,
notifications) are done.

## What exists

- **Permissions** are created by the app (`PermissionSynchronizer`): `record.<object>.<action>`
  (read, create, update, delete) for every object, `workflow.<id>.run` for every manual
  workflow, and the fixed `admin.*` ones. An install creates the permissions of its objects, no
  role.
- **Roles** are made on `/admin/roles` or with `rbac:item:add` (`WorkspaceRoles::createRole()`:
  `ROLE_` and capitals, a description, permissions and child roles), and assigned to members by
  an admin.
- **Navigation**: the top bar's **Records** leads to the home page (`HomeController`), which
  lists every object the user may read and every form they may fill in, alphabetically, in one
  list. Nothing groups them, nothing orders them, nothing hides an object nobody opens directly
  (a junction, a lookup list).
- **Packages**: documents of the kinds `Package`, `Object`, `Form`, `View`, `Translations`,
  `Seed`, `Workflow` (`fedale/metadata-driven-package-format`, JSON schemas under
  `schema/v2`); items with an id are tracked per installation (`ItemKind`) and upgraded three-way
  (installed version, new version, this instance), conflicts listed.

## Decisions

1. **How a package declares a role.**
   - **A `Role` document** (recommended), one per role:
     ```yaml
     kind: Role
     id: acme.role.sales
     spec:
       name: ROLE_SALES
       label: Sales
       description: 'Customers and orders: reads everything, writes the orders.'
       records:
         - { object: acme.customer, actions: [read] }
         - { object: acme.order, actions: [read, create, update] }
       workflows: [acme.workflow.send-quote]       # run permission of a manual workflow
       includes: [acme.role.viewer]                 # child roles, of this package
     ```
     Objects and workflows by id, so a rename follows; an object of a required package is
     allowed (by its id, as the fields' relations do).
   - A list of roles in the manifest: one file less, but the manifest grows with every role, and
     roles wouldn't be items with ids of their own (no per-role upgrade).
2. **The `admin.*` permissions in a package's role.**
   - **Not allowed** (recommended): a package gives rights on its own data and workflows, never
     the power to change the model, the members or the roles of the workspace. An admin adds them
     by hand to a package's role if they want.
   - Allowed: a "Sales manager" could manage members; a package downloaded from an index would
     then hand out administration rights.
3. **A role name the workspace already has.**
   - **Refused at install, as an object's name is** (recommended): "rename yours first". Names
     are the author's (`ROLE_SALES`), readable in `/admin/roles` and in the members page.
   - Prefixed by the package (`ROLE_ACME_SALES`): no collision, but long names, and the author
     can't choose.
4. **Upgrade.** A role is an item (`ItemKind::Role`), compared three-way like the others: its
   label, description, its permissions and child roles as sets.
   - **A role the new version drops becomes the workspace's** (recommended): it keeps its
     permissions and its members, no longer the package's. Deleting it would take rights away
     from people silently.
   - Deleted, like a view: consistent, but members lose their access in the middle of an
     upgrade.
   - Install and upgrade never assign a role to anyone: the admin does, on the members page.
5. **Where the navigation lives.**
   - **A navigation of the workspace, in the database, that packages add to** (recommended):
     sections (a label, an order) holding items (an object's list, a form, a view of an object),
     edited on a new admin page (`/admin/navigation`). A package ships a `Navigation` document
     whose sections are installed as its items, upgraded three-way (an admin's reordering kept).
     A workspace without packages benefits too.
   - Read only from the packages: less to build, but an admin couldn't group their own objects,
     and two packages couldn't be arranged together.
6. **What the navigation changes on screen.**
   - **The home page, grouped by section** (recommended), in the sections' order, each item
     shown only if the user may open it (as today); objects in no section under **Other**, and
     an item can be hidden (a junction, a lookup list). The top bar stays as it is.
   - A side menu on every page: more visible, but a new layout for every page, the console's
     included, and a design choice of its own.
   - A package can't take over the workspace's home page (several packages would fight over it).

## Not part of this plan

- Assigning roles at install (to the admin who installs, to everyone): the admin does.
- Field-level permissions (the roadmap's own item) and record-level rules (owner only).
- Dashboards, charts, a package's own home page or pages: an app is still made of objects,
  views and forms.
- Code in a package: out of scope, as before.

## Phases

### Phase 0: the format (`metadata-driven-package-format`)

- `DocumentKind::Role` (`roles/`) and `DocumentKind::Navigation` (`navigation/`), their JSON
  schemas under `schema/v2` (`role.json`, `navigation.json`); `PackageChecker`: the references
  resolve (objects, workflows, roles, forms, views of the package or of one it requires), no
  cycle in `includes`, no `admin.*`.
- Additive: the format stays `metadata-driven/v2`; an app that doesn't know the new kinds
  refuses the package with "unknown kind". Released as the next minor version; the app requires
  it.

### Phase 1: roles in a package (the app)

- Install: after the workflows (their run permissions exist then), `WorkspaceRoles::createRole()`
  per document, `ItemKind::Role`; a name collision refused before anything changes.
- Upgrade: three-way, decision 4; a removed role detached.
- Export: `metadata:package:export` includes the roles whose permissions all fall within what it
  exports (and child roles), and says which it left out.
- Docs: packages.md (the format, install, upgrade, export), access.md (a package's roles).

### Phase 2: the workspace's navigation (the app)

- Migration: `navigation_section (id, label, position, package item id)` and `navigation_item
  (id, section_id, kind: object|form|view, target, position, hidden)` in the workspace's schema,
  with row-level security as the other workspace tables.
- `/admin/navigation` (`admin.metadata`): sections created, renamed, reordered, deleted; items
  added, moved, hidden. Translations of the labels (`{t:…}` keys, as the other labels).
- The home page grouped by section (decision 6); an object deleted or archived drops out.
- Docs: admin.md (the page), views.md or a new section in the home page's guide.

### Phase 3: navigation in a package

- Install, upgrade (three-way, the admin's order and hiding kept), export (`--navigation`, or
  always when the workspace has sections over the exported items).
- The catalog (`metadata-driven-packages`): `fedale/registration` 1.1.0 with a role and a
  section, as the example; the catalog's check on the new kinds.
- Docs: packages.md; status.md.

Each phase on its own branch, with its tests (install, collision, upgrade with and without the
instance's changes, a dropped role, export; the home page per user's permissions) and its docs.
