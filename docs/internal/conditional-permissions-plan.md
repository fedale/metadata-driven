# Plan: conditional permissions (custom cells in a role's grid)

Status: **approved** on 2026-12-15 with the recommended option of every decision, and a group
being a role (decision 10).

Phase 1 (the rule engine) done on branch `rule_engine`: the `Rule` module
(`src/Module/Rule`), its Contract (`Rule`, `Group`, `Comparison`, `Reference`, `Operator`,
`ValueType`, `RuleJson`, `RuleSchema`, `VariableValues`, the interfaces) seeing only `Shared`,
`TypedValue` in its Domain, and in its Application `RuleValidator`, `PhpRuleEvaluator`,
`SqlRuleCompiler`, `RuleDescriber`, `RuleVariables` and the clock's variables (`NOW`, `TODAY`).
`RuleEvaluatorsAgreeTest` runs every rule both ways on a PostgreSQL table. Departures from the
design below:

- **A variable without a value fails every comparison**, the negative ones too (`neq`,
  `not_contains`), except `empty` on the variable itself: an API key with no user matches no
  rule about the user. A field without a value passes only the negative operators, as SQL's
  `(column <> value OR column IS NULL)`.
- **A list field has no SQL** (`UnsupportedRule`): its storage is the consumer's (tags, a
  many-to-many). Lists work as variables (`$CURRENT_USER.roles`) and in PHP.
- **An id compares as text** (`CAST(column AS TEXT)`), UUID or integer alike, lower case: no index
  on the column helps it. Phase 4 can give the column resolver a typed column if it matters.
- `CURRENT_USER` and its properties come with their consumer (phase 3), from the Access module.

Phase 2 (the rule editor) done on branch `rule_editor`, built with the user's choices (the
sentence from the server, the JSON in a textarea without JavaScript): `RuleType`
(`src/Module/Rule/UI/Form`), a textarea of the rule's JSON with the field's problems carrying the
path of their condition; the `rule_widget` block (`templates/form/rule.html.twig`, a form theme of
`twig.yaml`); `rule_builder_controller.js`, which hides the textarea behind all / any groups of
field, operator and value rows and writes the JSON back on every change; `RuleDescribeController`
(`POST /rule/describe`), the rule in words and its problems for the schema it is sent (side-effect
free, so the schema comes from the request); the `md-rule-*` styles on gridview tokens (light and
dark). Departure: no throw-away page in the test kernel. `RuleTypeTest` renders and submits the
field through the form factory and Twig, `RuleDescribeControllerTest` covers the endpoint, and the
widget was driven in a browser on a standalone page of its rendered markup.

Phase 3 (policies stored and edited) done on branch `record_policies`, merged on 2026-12-15:

- **Storage**: `auth_record_policy` in every RBAC schema (the workspace's data schema since
  `Version20261216100000`; migration `Version20261215180000`, the
  schema of no workspace included; `WorkspaceProvisioner` for new workspaces), no foreign key:
  fedale/rbac-bundle renames an item by making a new one and dropping the old, which would
  cascade. `RecordPolicies` (Access, Application) keeps the rows in step: `WorkspaceRoles` calls
  it on a role renamed, deleted, or losing the permission; it listens to objects and fields
  renamed and purged (`RuleFields::rename()` in the Rule Contract rewrites rules).
  `AccessContract\Policy`: `RecordPolicy`, `PolicyPart` (the parts per action, decision 4),
  `RecordPoliciesInterface`. Saving grants the permission; `holdsUnconditionally()` is the
  "no more power through policies" check, memoized per request.
- **Variables**: `CURRENT_USER` and `CURRENT_USER.email` from the User module
  (`CurrentUserVariables`, the security user's id and email), `CURRENT_USER.roles` from Access
  (`CurrentRolesVariables`, down the hierarchy through `RoleHierarchy`); none for an API key.
- **Schema**: `RecordRuleSchemaInterface` (Record Contract), fields typed from their widget;
  without many-to-many, rollups, formulas, files, passwords. Row rules also drop list (tags)
  fields, which have no SQL (`PolicySummary::forRows()`).
- **UI**, departing from the design at the user's request (2026-12-15): **a left click** on a
  cell opens its menu (Allow, Deny, Custom…; Space / Enter from the keyboard), no right-click
  nor "⋯"; without JavaScript the click still toggles. The custom page
  (`AdminRolePolicyController`, `/admin/roles/{role}/permissions/{object}/{action}`) has a
  section per part rather than tabs, presets as text (`$NAME` for a variable, offered by a
  datalist), and a "not applied yet" notice. `RoleEditability` is shared by both role pages.
  Admin may use the Rule module's UI (`RuleType`) in deptrac.
- **Left for phase 4**: the cache of compiled policies keyed by a revision; enforcement.

Phase 4 (read enforcement) done on branch `record_scope`:

- **Scope**: `RecordScope` / `RecordScopeInterface` in the Access Contract, `RecordScopes`
  (Access, Application) memoized per principal and action for the request; `ofRole()` for a
  workflow's step acting as a role. `ActingPrincipal` tells who acts (a member, an API key's
  roles), shared with `CurrentRolesVariables` and `RecordPolicies`.
- **Who reads** stays `FieldAccess` (Record): `scope(object, action)` is the role's within
  `asRole()`, every row with no one signed in, else the principal's; `canRead()` also asks the
  read policy's field list (only when the scope reaches rows: no row at all is the object's
  gate, checked by the callers). `canWrite()` keeps the restriction alone: write lists are
  phase 5.
- **SQL**: `RecordScopeSql` (Record, Infrastructure) compiles the scope with the values written as
  quoted literals, not bound, so one condition fits positional and named queries and the
  subqueries of a select list; an `UnsupportedRule` or a field gone selects no row. The store's
  reads take an optional `RecordScope` (null = every row, for the pipeline's own reads and the
  integrity checks); `RecordTable::andReadable()` scopes the grid, its counts and exports, the
  tags in use, related labels (relation joins, many-to-many lists), the search on related
  labels, rollups, the lookup (pickers and labels) and file references; the history grid keeps
  the lines of records in scope (deleted ones judged on their last values).
- **Departures**: a record's junction rows follow the record, not the junction's scope (they are
  its value, and a form saving them would drop the hidden ones); `each()` (package seeds and
  upgrades) reads every row. A delete's cascade label is taken from the row read whole, not the
  lookup. No revision cache: scopes are memoized per request, rules compiled per query (cheap).
  Fixed on the way: `DbalRecordStore::search()` selected its columns unaliased while the table
  was aliased `t`, which broke the API's lists of an object with a rollup.
- **Left for phase 5**: write scopes, field lists on write, validation, presets; a formula or
  rollup left in a field list shows what it computes (documented).

Phase 5 (write enforcement) done on branch `record_write_scope`, with decisions 5 (a) and 6 (a):

- **Scope**: `RecordScope::$policies`, the action's policies of the roles giving it (an empty one
  for a role with none), in the order of their names; `conditionsWrites()` is false when none
  conditions anything (no role in between, or one with no condition at all).
- **`RecordWritePolicies`** (Record, Application), called by `RecordManager`: on an edit or a
  delete the policies whose item rule the stored record matches (none: refused, a validation
  error on an edit, `RecordDeleteRestricted` on a delete); presets set on the input before the
  denormalization; then one policy must allow the fields changed, the item rule after the write
  (edit) and the validation. Rules run in PHP (`RuleEvaluatorInterface`) on the record's values;
  one that can't be evaluated fails. `RecordManagerInterface::permits()` makes the record page
  read only and hides Delete for a record out of the rows.
- **Fields**: the user's input only, and only what it changes (a form sends every field it
  shows): on create the fields given a value (false included: a form sends no value for a field it doesn't offer), on edit those whose
  value differs from the stored one. `FieldAccess::canWrite($object, $field, $creating)` also
  asks the policies' lists (any role's), for the forms, the import's columns and the API's
  schema; `writeErrors()` keeps the restriction alone.
- **Departures**: presets of several roles merge (the first role's wins a field) rather than
  only the passing role's, as the role is chosen after the values are validated. Junction rows
  and cascaded deletes keep their own permissions only. Share has no feature yet: its conditions
  stay stored only, the page says so.
- Fixed on the way: `RecordScopes`' loop variable shadowed its `$role` parameter, so a principal
  allowed by no role of theirs could get no row instead of every row.

Phase 6 (docs) done on branch `conditional_permissions_docs`: `admin.md` (the cell's menu and the
conditions page), `workflows.md` (whose conditions a step follows), `packages.md`, the glossary;
`access.md` and `api.md` were written with phases 4 and 5. With it the plan is complete, but for the
optional parts (phase 0, workflows' `Condition` on the engine).

**A gap found while writing them**, closed on branch `grant_without_conditions`:
`AccessChecker::canGrant()` and `userCanGrant()` asked whether a permission was held, not whether it
was held with no condition, so it could be handed out wider through the members page, an API key or
a workflow. Both now ask `RecordPolicies` (`givenUnconditionally()`); a step with no `act_as` takes
the permission with no condition from its activator always, and from whoever triggered it when they
are not signed in (the worker, where no condition would apply).

Revised on 2026-12-15 after the user's first review: the engine and its editor are a module of
this app, not a package nor a gridview-bundle control (decision 1 settled); a rule may test the
user as well as the record (`$CURRENT_USER.roles contains ROLE_SALES`), so `created_by` is no
longer a prerequisite, only what "my own records" needs.

## What the user asked

The role's permission grid (`admin/_role_permissions.html.twig`, done on 2026-12-15) gets a
third state per cell, after deny (red no-entry) and allow (green check): **custom** (an orange
icon, as in Directus' role page), "allowed, with conditions". Right-clicking a cell opens a menu:
Allow, Deny, **Custom**. Custom opens the cell's settings:

- **field permissions**: which of the object's fields the action reaches;
- **item permissions**: dynamic rules built from the object's fields, operators and values or
  system variables (`owner equals $CURRENT_USER`), each rule followed by another with AND or OR;
- per action, what applies:

| Action | Item rule | Field permissions | Field validation | Field presets |
|---|---|---|---|---|
| View (`read`) | yes | yes | — | — |
| Edit (`update`) | yes | yes | yes | yes |
| Create (`create`) | — (no row yet) | yes | yes | yes |
| Delete (`delete`) | yes | — | — | — |
| Share (`share`) | yes | — | — | — |

Create, Delete and Share aren't in the user's list; the table above is the proposal (decision 4).
Validation and presets follow Directus: validation is a rule the values written must match;
presets fill fields with fixed values or variables (`$CURRENT_USER`, `$NOW`).

The rule builder must stand on its own: the user expects other parts of the app to reuse it.

A rule may test the user rather than the record: "the current user is in this group"
(`$CURRENT_USER.roles contains ROLE_SALES`). Such a rule holds for every row or for none, an
"allow only if…", and mixes with the record's fields under AND / OR.

## What exists today (researched 2026-12-15)

- **Every record check is yes/no on the whole object**: `AccessChecker::canRecords()` →
  `can('record.<object>.<action>')`, made in controllers and services, never in SQL.
  `RecordManager` doesn't check record permissions at all (only field ones).
- **No single query layer.** The SQL choke points a row rule must reach:
  - `DbalRecordGridSource::filtered()` (grids, counts, CSV/XLSX export, bulk selection,
    `RecordCounter`);
  - `DbalRecordStore`: `find`, `idsByValues`, `each`, `latest`, `search` (API lists, workflow
    searches), `update`, `softDelete`, `referencingIds`, `countReferencing`;
  - `DbalRecordLookup::query()` (relation pickers and their labels);
  - `RecordTable::mayRead()` (rollups and related labels, yes/no today);
  - `DbalActivityGridSource` (history), `ReadableFiles` (downloads).
- **Field restriction** (`FieldRestriction` on `core.metadata_field.restriction`,
  `field.<o>.<f>.read|write`, enforced by `Record/Application/FieldAccess`) is a flag per field
  plus a permission, not a per-role list. Per-role field lists come on top of it.
- **Conditions already in the app**, none reusable as is:
  - workflow `Condition` (`{all|any: [...]}` or `{field, op, value}`, operators `eq neq lt lte
    gt gte contains not_contains starts_with ends_with in between empty not_empty`), PHP only
    (`ConditionEvaluator`), values with `{{ path }}`;
  - workflow search `where` → `RecordFilter` → parameterised SQL in
    `DbalRecordStore::searchClause()`: the closest thing to a rule compiler, AND only;
  - field condition (`{field, values}`), rollup conditions, gridview's `FilterCriterion` (AND only).
- **Variables** exist only in workflows (`DataChain`, roots `$user` = `{email, roles}`, `$now`,
  `$today`, `$workspace`…). No `$CURRENT_USER`.
- **Users are emails** to RBAC; `User` has a UUID. **`created_by` is a column of every record
  table but is never written nor read**, and there is no field type holding a user. Today
  `<field> equals $CURRENT_USER` has nothing to compare with; a rule on the user alone
  (`$CURRENT_USER.roles contains …`) needs none of it.
- **RBAC** (`fedale/rbac-bundle`): `auth_item_child` (role → permission) has no data column;
  rules (`AuthRule`, `RuleInterface::execute()`) answer yes/no for one subject, so they can't
  filter a list. The policies need storage of their own.
- **Defaults and validation** run in `RecordManager::create()` / `update()`:
  `assertWritable` → `beforeWrite` (workflows) → `validValues` (denormalize, defaults on create,
  conditions, validator) → store. Presets and validation per role hook in there.

## Design

### 1. The rule engine: a module of its own

A new module, `src/Module/Rule/{Contract,Domain,Application,Infrastructure,UI}`, knowing nothing
of records, roles or permissions: they are its first consumer, not its only one (workflow
conditions, searches, rollups, a grid's saved filters could follow). Deptrac lets any module use
its `Contract`; the module itself sees only `Shared`.

- **Model**: an immutable tree. `Group` (`all` = AND, `any` = OR, children) and `Comparison`
  (subject, `op`, operand). The **subject** is a field of the record (`status`) or a
  **variable** (`$CURRENT_USER.roles`); the operand is a literal, a list, a variable or, later,
  another field. A comparison whose subject is a variable tests the context, not the row: it
  holds for every row or for none, and the SQL compiler folds it to `TRUE` / `FALSE`. The JSON
  shape is the workflow `Condition`'s, so workflows can move onto it later:

  ```json
  {"any": [
      {"var": "CURRENT_USER.roles", "op": "contains", "value": "ROLE_MANAGER"},
      {"all": [
          {"field": "status", "op": "in", "value": ["open", "review"]},
          {"field": "amount", "op": "lte", "value": 1000}
      ]}
  ]}
  ```

  "Each rule followed by another with AND or OR" is a flat chain in the UI, but a flat chain
  mixing AND and OR is ambiguous. The model keeps **groups**: in the UI a group has one
  connector (AND or OR) for its rows, and "Add group" nests another (decision 2).
- **Schema**: what a rule may name, given by the consumer: fields (name, label, type,
  operators allowed per type, choices), variables (name, label, type). The engine validates a
  rule against it (unknown field, operator not allowed for the type, value of the wrong type)
  and reports errors by path, translatable.
- **Variables**: `VariableProviderInterface`, a tagged registry; a variable has a type and may
  have properties. The Access module registers `CURRENT_USER` (its id; `.email`, `.roles`: the
  roles held, directly or through another role), `NOW`, `TODAY`, `CURRENT_WORKSPACE`; another
  consumer registers its own. "In this group" is a role for now (decision 10). A variable
  resolving to null (an API key acting as a role has no user) makes a comparison false: rules
  fail closed.
- **Evaluators**: `PhpEvaluator` (a record as an array → bool: validation, a single record),
  and `SqlCompiler` to a DBAL expression with bound parameters, through a `ColumnResolver` the
  consumer gives (field → SQL expression). `empty` / `not_empty` and null are defined once for
  both, and a test suite runs every operator through both and asserts they agree.
- **Rendering**: a rule as a readable sentence ("Created by is the current user, or…"), for the
  grid's tooltip and the role page.
- **UI**, in the module's `UI` layer: a Symfony form type (`RuleType`, the rule as JSON in a
  hidden input, validated against the schema on submit), its Twig widget and a Stimulus
  controller (`rule_builder_controller.js`). Rows of subject (a field or a variable), operator
  (those of the subject's type), value (a control following the type, or a variable), add rule /
  add group, AND/OR per group. `md-rule-*` classes, colours from `--gv-*` tokens, light and
  dark. Any page of the app embeds it with a schema.

### 2. Policies: storage and semantics

- **Cell states**: deny = no permission (as today); allow = the permission and no policy;
  custom = the permission **and** a policy row. Giving custom grants the permission too, so
  RBAC stays the first gate and everything checking `canRecords()` keeps working.
- **Storage**: a table next to the workspace's `auth_*` tables, in its RBAC schema:
  `auth_record_policy (role, object, action, item_rule json null, fields json null,
  validation json null, presets json null, updated_at)`, primary key `(role, object, action)`.
  `fields` null = every field. Listeners keep it in step: role renamed or deleted, object
  renamed or purged, field renamed or purged (a rule naming a purged field becomes invalid and
  is flagged on the role page, never silently widened).
- **Several roles** (decision 3): a user may read a row if **any** of their roles allows the
  action on it (roles' item rules OR-ed; a role with plain allow means every row). Fields: those
  of the roles whose rule matches the row (in lists: the union of the roles granting the
  action, then per row where it matters). A write passes when one role whose rule matches the
  row allows every field written and its validation passes; that role's presets apply.
- **The super admin** skips every policy, as today.
- **No more power through policies**: you may set a policy on a role (or give plain allow) only
  for an object and action you hold **without** a policy yourself. A narrower right can't hand
  out a wider one, and comparing two rules for inclusion is undecidable in general.
- **Cache**: the compiled policies of a workspace, per role, keyed by a revision bumped on
  every change (as `MetadataRevision` does for the metadata).

### 3. Enforcement

- **One service** in the Access Contract, `RecordScopeInterface::for(object, action)`: none
  (no right), all (plain allow on some role), or a rule (the roles' rules OR-ed), already bound
  to the principal's variables. Every SQL choke point listed above ANDs its compiled form; the
  PHP evaluator answers for one record already loaded.
- **Read**: grids and their counts, exports, bulk selection, the record page (out of scope =
  404, not 403: its existence isn't leaked), the API list and show, relation pickers, search,
  history, file downloads. A related record out of scope is named by its id, as a related
  record of an object you can't read is today (`mayRead()` becomes per row).
- **Update, delete, share**: the stored row must match the rule (`UPDATE … WHERE id = ? AND
  <rule>`, 0 rows = refused). Whether the row must still match **after** the update is
  decision 5.
- **Field permissions**: `FieldAccess::canRead()` / `canWrite()` also ask the policy's field
  list. The existing restriction still applies: both must allow.
- **Validation**: the rule on the values after the write (stored values merged with the input),
  `PhpEvaluator`, errors as form errors in the record's language.
- **Presets**: applied in `RecordManager` before the type defaults, to fields the input leaves
  out (on create; on update only to fields not yet set, decision 6). Variables allowed.
- **Workflows** acting as a user or as a role (`WorkflowEngine::allow()`, `actAs`) and **API
  keys** (acting as a role) get the same scope. Imports run as the user: same scope.

### 4. The grid's third state and the custom page

- The cell keeps left-click = toggle allow/deny; a custom cell clicked asks before dropping its
  policy. **Right-click** (and the ContextMenu key / Shift+F10, and a small "⋯" shown on hover
  and focus, for touch and keyboard: decision 7) opens a menu: Allow, Deny, Custom…
- Custom… opens `/admin/roles/{role}/permissions/{object}/{action}` (a page in the admin's
  layout, linked back to the role): tabs per the table above, the rule control from the bundle,
  the field checklist, the presets list (field + value or variable). Saving creates or updates
  the policy and grants the permission.
- The custom cell shows the orange icon; its tooltip is the rule's sentence.
- **Reset to default** keeps its meaning: back to the state the page opened with.

### 5. Packages

The package format's roles name read, create, update, delete only. A policy isn't exported (as
`share` isn't), until the format gets a `policies` section (a format change, decision 8).

## Phases

Each phase on its own branch, with its tests and docs, reviewed before the next.

0. **Who wrote a record** (for "my own records" only; rules on the user don't need it):
   `created_by` written on insert (the user's UUID; null for an API key or a workflow acting as
   a role), read into `RecordOutput`, shown as a system field "Created by" (a member's name),
   filterable. Optional, decision 9: a `user` field type (a member picker) for "assigned to".
1. **The rule engine**, the `Rule` module's Domain and Application: model, JSON, schema
   validation, variables registry, PHP evaluator, SQL compiler (DBAL), rendering, with tests
   (both evaluators agreeing on every operator). No consumer yet.
2. **The rule editor**, the module's UI: `RuleType`, widget, Stimulus controller, styles,
   translations, a functional test on a throw-away page of the test kernel.
3. **Policy storage and the custom page**: `auth_record_policy` (migration per workspace), the
   listeners, the context menu and third state in the grid, the custom page saving rules,
   fields, validation, presets. Still not enforced: a banner says so until phase 4 lands (or the
   page stays behind a flag). After phase 4 the banner stays on the write actions' pages only.
4. **Read enforcement**: `RecordScopeInterface`, every read choke point, field lists on read.
   The biggest phase: a test per choke point, with a role allowed to see only its own rows.
5. **Write enforcement**: update/delete/share scope, field lists on write, validation, presets;
   workflows, API keys, imports.
6. **Docs and catalog**: `access.md` (custom cells), `admin.md`, `api.md` (out-of-scope rows),
   `workflows.md`; afterwards, optionally, workflows' `Condition` moved onto the engine.

Phase 0 is independent of the others: it can come at any point before "my own records" is
needed.

## Decisions (recommended option first)

1. ~~Where the engine lives~~: settled by the user, a module of this app (`Rule`), its editor
   included.
2. **AND / OR**: (a) groups, one connector per group, nesting allowed; (b) a flat chain, AND
   before OR (as in SQL), no groups.
3. **Several roles**: (a) any role allowing is enough (OR), fields and presets from the role
   whose rule matches; (b) a stricter merge, every role's rule required.
4. **Create, Delete, Share**: (a) as in the table above (create: fields, validation, presets;
   delete and share: item rule); (b) only read and update get custom settings for now.
5. **Update and the rule**: (a) the row must match before and after (no editing a row out of
   your reach, e.g. reassigning it to someone else); (b) only before, as Directus does.
6. **Presets on update**: (a) only on create, plus fields still empty on update; (b) on every
   write, overriding the input.
7. **Opening the menu**: (a) right-click, the ContextMenu key and a "⋯" on hover/focus;
   (b) right-click only.
8. **Packages**: (a) policies stay out of exports for now; (b) extend the format in this work.
9. **A `user` field type**: (a) later, `created_by` covers "my own records" first; (b) in phase 0.
10. **"The user is in this group"**: (a) a group is a role (`$CURRENT_USER.roles`), nothing new
    to build; (b) groups as records of an object (a "Team" with its members), which needs the
    `user` field type of decision 9 first.
