# Plan: field-level permissions

Status: **approved** on 2026-12-04 with the recommended option of every decision (the first one
of each, "Decisions" below).

Phase 0 (related labels behind their object's right) done on branch `related_labels_access`:
`RecordTable::mayRead()` (the rollups' rule: no one signed in, nothing checked) gates the label
join, the many-to-many label list and the search on a related label in
`DbalRecordGridSource`, and `RecordFormFactory::labelsOf()`. A record of an object the user can't
read is named by its id, as a record without a label, rather than "—": no second way of showing
the same thing.

Phase 1 (the model and the storage) done on branch `field_restrictions`:
`FieldRestriction` (`write`, `read`) on `core.metadata_field.restriction` (migration
`Version20261204180000`; run `make db` and `make db-test`), `MetadataManager::restrictField()`
(`RestrictFieldHandler`, its rules: no system field, no computed field for writing, no required
field without a default, no label field for reading; `useAsLabel()` and the settings keep them),
`FieldDefinitionDto::$readGuards` computed by `MetadataSnapshotLoader` (a formula or a rollup
inherits its sources'), `field.<object>.<field>.<read|write>` made and kept by
`PermissionSynchronizer`, `AccessCheckerInterface::canField()`, and `FieldAccess` in the Record
module. The default label field skips a field restricted for reading. Two departures:

- **One column, not two booleans**: reading is never restricted without writing (decision 2), so
  the two booleans had a combination with no meaning; `FieldRestriction` has the two that do.
- **At the user's boundaries, not in every read of the storage** (decision 3): the record
  manager itself works on whole records (the conditions read the deciding fields of the stored
  record, the validation and the workflows run after a write need every value), so hiding a
  field there would empty it on the next update. The fields are taken out where a record
  leaves for a user (`RecordManager`'s reads and the records it returns, the grid, which doesn't
  even select them) and refused where a user's input enters (`RecordManager::create()`,
  `update()`, `check()`, before a workflow adds its own values). One service, `FieldAccess`,
  for both; a path added later reads through one of them.

**Known gaps in phase 1**, found by a security review after the merge, fixed on branch
`field_restriction_gaps` before phase 2 (no migration):

1. **Conditions wrote a restricted field.** `assertWritable()` checked the keys of the user's
   input only, so changing a deciding field made `applyConditions` empty a field the user may
   not write. `RecordManager::emptiedByConditions()` refuses it on the deciding field ("This
   change would empty a field you may not change."), on update only, for a field that applied
   before and is not among the input's values. It doesn't ask whether the field holds a value:
   the answer would tell a value the user may not read. A workflow run before the write that
   changes the deciding field is refused the same way (the user's write empties the field).
2. **`check()` told about a field the user can't read.** It returned the "restricted" error with
   the validation's errors (a uniqueness error said the value existed). It now returns the
   refusal alone, without validating, as `create()` and `update()` fail before validation.
3. **A label derived from a restricted field.** `FieldReach` (the fields reading a field
   reaches, through formulas and rollups, transitively; the snapshot's `readGuards` are computed
   with it too) and `RestrictedLabels` (the label fields a change would make read a field
   restricted for reading, the ones that did already left out) are checked when a label field is
   chosen (`metadata.label_reads_restricted`), when a field is restricted for reading (any
   object's label: `metadata.restriction.label_field`) and when a computed field's settings
   change (`metadata.label_reads_restricted`).
4. **`findReferencing()` read a restricted relation.** It now refuses a relation the user may
   not read (`assertReadable()`), and `referencing()` leaves out the groups of such relations.
5. **Found on the way: the metadata loaded without end.** Computing `readGuards` asked the
   catalog for a rollup's references, and a rollup through a many-to-many field finds its target
   in the metadata registry, which, in a transaction (or on a cache miss), loads the snapshot
   again: any write with such a rollup in the workspace never ended. `MetadataSnapshotLoader`
   now finds a rollup's references in the snapshot it builds.

Phase 2 (the screens) done on branch `field_restriction_screens` (no migration):

- **Admin**: the field's page has **Who reads and writes it** (whoever reads or changes the
  object, or the roles giving the field's permissions; a formula or a rollup restricted through
  its sources says so) and the restriction's form (`admin_field_restriction`); the roles page
  lists a field's permissions under its object ("Employees: Salary, read",
  `Permissions::fieldOf()`); `metadata:field:restrict` for the console.
- **Records**: `RecordFormFactory::addControls()` leaves out a field the user may not read and
  disables one they may not write (record form, forms of several objects, junction rows);
  `FormDefinitionFormFactory::input()` drops the values of unwritable fields (a new record's data
  holds their defaults) and `FormRecordManager` doesn't ask a form-required field of who may not
  write it; `RecordGridFactory` leaves out the columns of unreadable fields, the virtual columns
  joining one and the initial sort on them (the source would refuse them; the export follows the
  grid); `ImportColumns` offers no unwritable field and matches on no unreadable unique field;
  `DbalRecordLookup` refuses a dependent filter on an unreadable relation;
  `FileController` checks the field holding the file (`FileReferences::fieldsHolding()`,
  decision 8); `RecordTransitions` offers and takes no transition of a status the user may not
  write.
- Docs: access.md ("Restricting a field"), admin.md, console.md, import.md, views.md.

Phase 3 (workflows) done on branch `field_restriction_workflows` (no migration):

- **Reads**: a manual run's record, the editor's test and `search_records` already read through
  the finder as the user; a filter, a sort or an upsert's match on a field they may not read now
  fails the step with its reason: `RecordManager::assertReadable()` throws `InvalidRecordSearch`
  (it threw `\InvalidArgumentException`, which the engine let through and broke the run).
- **Writes**: `set_values` refuses a field the writer may not write, by name, and needs its
  permissions held by the activator; the write steps need them held by the triggerer and the
  activator (`WorkflowEngine::allowFields()`, `allow()`'s rule: a queued run has no one signed in
  to check). A step with `act_as` reads and writes the fields as the role:
  `FieldAccessInterface::asRole()` (Record contract, implemented by `FieldAccess`), where the
  role's permissions (`roleGives()`) decide instead of the user's, signed in or not.
- A run after a write still sees every field, and its log stays for `admin.workflows`.
- Docs: workflows.md ("Permissions"), access.md.
- Found after the merge by a security review, fixed on branch
  `field_restriction_transition_step`: the `transition` step took a status restricted for
  writing without its permission (`RecordTransitions::apply(asRole: true)` skips the user's
  checks, the field's included). It now checks the field as a write step does.

Phase 4 (packages) done on branch `field_restriction_packages` (no migration), with the
format's 2.11.0 (tagged 2026-12-05) and the catalog's dependency raised:

- **The format**: a field's `restricted: write | read` (one value, as the app's
  `FieldRestriction`, not the list the decision wrote) and a Role's `fields: [{ field, actions }]`.
  The checker refuses a computed field restricted for writing, the label field restricted for
  reading, and in a role a field twice, one not restricted, or reading one restricted for
  writing only. A restriction added, lifted **or changed** needs a minor: the decision said a
  patch for a lifted one, but a patch that shows every user a salary is what a harmless update
  must not do.
- **The app**: `PackageInstaller` restricts the fields once every label field is chosen;
  `PackageUpgrader::restrict()` loosens before the objects change (a field may become a label
  field) and tightens after; `PackageExporter` writes `restricted` and refuses no longer a role's
  field permission (its object exported, or another package's, which the export then
  requires); `PackageRoles` gives, compares and exports `fields` (`RoleTargets::$field`).
- Docs: packages.md, access.md.

## Goal

Today a role gives rights on an object's records as a whole: `record.<object>.<read|create|
update|delete>`. A workspace can't say "the clerks see the employees, not their salary", or
"anyone reads the order, only the managers change its discount". This plan lets an admin
**restrict a field**, for reading, writing or both: the field is then read or written only by
whom a role gives the field's permission, on top of the object's.

## What exists

An inventory made on 2026-12-04 of every path a field's value takes:

- **Storage** is the single funnel. `RecordTable::selectList()` selects every stored column but
  the write-only ones (a password), and `hydrate()` builds the `RecordOutput`;
  `DbalRecordStore::insert()`/`update()` write whatever keys they're given.
  `RecordInputDenormalizer` already refuses a value for a computed field. The one per-field
  filter in the code base is `RecordTable::isWriteOnly()`, which every reader goes through
  (`DbalRecordGridSource::readableField()` for filters, sorting and the quick search too).
- **Readers**:
  - the grid and its exports, which fetch the whole record and show the grid's columns;
  - the record page and its form views;
  - the forms of several objects;
  - lookups and dependent selects, which fetch the label field only;
  - the labels of related records in the grid, many-to-many lists and forms;
  - rollups, the only reader checking the related object's right today;
  - workflows: trigger data, `search_records`, manual runs, run logs;
  - notifications, which store the text rendered from fields;
  - seeds exported with a package;
  - file downloads, checked per object holding the file, not per field.
- **Writers**:
  - the record form and the forms of several objects;
  - the import (wizard and background), whose `ImportColumns` already filters fields;
  - workflow steps (`set_values`, `create`, `update`, `upsert`);
  - status transitions;
  - seeds.
- **Paths with no user**, so no check by design: `record:import`, `workflow:run`, a workflow run
  after a write (`RunWorkflow`), installing a package.
- **Permissions**: `PermissionSynchronizer` makes `record.*` per object on the object's events.
  `AccessChecker::canRecords()` checks them. `record.<object>.<action>` is spelled out in six
  places (roles page, package roles, validator).

A gap found on the way, independent of this plan: **a related record's label is shown without
checking the right to read its object** (grid joins and many-to-many lists, the search on a
related label, the labels in a form). Rollups and the referencing panel check it. A user without
`record.customer.read` reading orders sees each order's customer name.

## Decisions

1. **Which fields carry a permission.**
   - **Only the restricted ones** (recommended). A field follows its object's rights, as today,
     until an admin restricts it, for reading, writing or both. Restricting it makes
     `field.<object>.<field>.read` and/or `.write`. An existing workspace changes in nothing, and
     the roles page lists a permission only where it means something.
   - Every field always has its two permissions, granted by default. This is uniform, but two
     RBAC items per field (hundreds per workspace) and every role to keep in step when a field is
     added.
2. **What "read" and "write" restrict.**
   - **Read hides the field everywhere a user reaches it; write leaves it shown, read-only**
     (recommended).
     - Without read, the field isn't selected: no column, no control, no export, no filter, sort
       or search on it (a filter would tell its value by elimination), no value in a manual run's
       form.
     - Without write, its control is disabled and a value for it in an input is refused, by name
       (not ignored silently).
     - Write needs read: restricting writing alone is allowed, restricting reading restricts
       writing too.
   - Read and write as independent rights (write without read): an odd case (a field filled
     blind) for twice the combinations to explain.
3. **Where it's enforced.**
   - **In the storage, for the signed-in user** (recommended), where the passwords are kept
     out:
     - `RecordTable` leaves an unreadable field out of the select list, as a write-only one.
     - `readableField()` refuses it in a filter, a sort or a search.
     - `RecordInputDenormalizer` refuses a value for a field without write.

     Every path above gets it at once, and a path added later can't forget it. With no signed-in
     user (commands, the workflows run after a write, package installs), nothing is restricted,
     as with `canRecords` today.
   - In each controller and form: as many places to keep right as there are paths (eleven
     today), and a value fetched but not shown would still sit in the form's data.
4. **Fields derived from a restricted one.**
   - **A formula or a rollup over a restricted field is restricted for reading the same way,
     automatically** (recommended). It inherits the union of its sources' read restrictions,
     shown on its page, so `salary * 12` can't leak the salary.
   - Left to the admin: a warning on the formula's page, nothing enforced.
5. **The label field.**
   - **Can't be restricted for reading** (recommended). It names a record wherever a relation
     points at it (lookups, grids of other objects, forms, notifications). Restricting it is
     refused: "choose another label field first".
   - Restricted like any other, a related record then shown by its id: every relation picker of
     the workspace becomes unusable for the users without it.
6. **Required fields.**
   - **A required field without a default can't be restricted for writing** (recommended). Who
     may create records must be able to fill it in; give it a default first.
   - Allowed, and creating a record refused to whom can't write it: a role with
     `record.x.create` that can't create anything.
7. **Workflows.**
   - **What runs for a user is restricted as the user; what runs on its own is not**
     (recommended).
     - A manual run's form and `search_records` for the activator leave the unreadable fields
       out; `set_values` refuses the unwritable ones.
     - A run after a write sees every field (as today it sees every record).
     - Its log stays visible to the holders of `admin.workflows`, who write the workflows and so
       already choose what an email or a webhook sends. The guide says so.
   - Restricted in every run, as the user who made the write: a workflow keeping a salary's
     history couldn't read the salary.
8. **Files.**
   - **A file field restricted for reading restricts its downloads** (recommended).
     `FileController` checks the field holding the file, not only its object.
   - Left per object: the link to a restricted file, known from elsewhere, still downloads it.
9. **Packages.**
   - **A later phase, with the format's next minor** (recommended). An object's field carries
     its restriction (`restricted: [read, write]`); a `Role` gives field permissions
     (`fields: [{ field: acme.employee.salary, actions: [read] }]`). Both are installed,
     upgraded three-way and exported as the rest. The first phases ship without, and a package
     export says the restrictions it leaves out.
   - In the first phase: the format, the app and the catalog in one go, before anyone has tried
     the feature.
10. **The gap on related labels.**
    - **Fixed first, as its own phase** (recommended): a related record's label is shown only
      when its object is readable, by its id otherwise (`#0190a1b2`, as a record without a label). This is a fix of what
      exists, and the rest builds on the same check.
    - Fixed along with the label field (phase 1), or left as it is.

## Not part of this plan

- **Per-record rules** (only one's own records, a region's): a different mechanism, on rows.
- **Hiding a field from the admins**: an admin of the model (`admin.metadata`) sees and edits
  every field's definition; restricting it hides its values in records, not its existence.
- **The audit of who read what**: a follow-up of audit/timeline.

## Phases

### Phase 0: related labels behind their object's right

- In `DbalRecordGridSource` (joins, `linkLists`, the search on a related label) and in
  `RecordFormFactory::labelsOf`: a label of an object the user can't read is not fetched, the
  record named by its id (`RecordLabels::fallback()`); the search doesn't match on it.
- Tests: the grid, the many-to-many list, the search and a form, with and without the target's
  right. Docs: access.md.

### Phase 1: the model and the storage

- **Migration**: `core.metadata_field.read_restricted`, `write_restricted` (booleans, false).
  `FieldDefinitionDto` carries both.
- **Metadata**: `MetadataManager::restrictField()`, with the rules of decisions 2, 5 and 6, and
  the derived restriction of decision 4, computed when the metadata is read (no column).
- **Permissions**: `Permissions::field()`. `PermissionSynchronizer` makes them on the field's
  events (restricted, renamed, purged) and removes them when the field is no longer restricted.
  `AccessChecker::canReadField()`, `canWriteField()`.
- **Storage**: `RecordTable` and `readableField()` (decision 3); `RecordInputDenormalizer`
  refuses an unwritable field.
- **Tests**: every rule; the storage with and without a user; a formula inheriting.

### Phase 2: the screens

- **The field's page in the admin**: "Who reads it" / "Who writes it", restricted or not.
- **The roles page**: an object's restricted fields under it, read and write.
- **Screens left to check** (the storage already leaves the field out; the screens must not
  break): the grid's columns, filters and settings; the record page and its form views; the
  forms of several objects; exports; the import's columns (`ImportColumns`); lookups'
  dependent filters; `FileController` (decision 8).
- **Tests**: each screen, as a user with and without the field's rights. Docs: access.md
  ("Restricting a field"), admin.md, records.md where a screen changes.

### Phase 3: workflows

- Manual runs, `search_records`, `set_values` and the editor's test as in decision 7.
- **Tests**: a manual run and each step, as a user with and without. Docs: workflows.md.

### Phase 4: packages

- **The format** (`metadata-driven-package-format`, next minor): a field's `restricted`, a role's
  `fields`; `ItemStates` and `VersionCheck` (a restriction added needs a minor, removed a patch).
- **The app**: install, upgrade three-way, export.
- **The catalog**: its check on the new keys.
- Docs: packages.md.

Each phase on its own branch, with its tests and its docs.
