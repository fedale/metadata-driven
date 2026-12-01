# Plan: computed fields

Status: **approved** on 2026-12-01 with the recommended option of every decision (the first one
of each, "Decisions" below). Phase 0 (the language) done on branch `formula_language`, merged into
`main` on 2026-12-01: `Parser`, `TypeChecker`, `SqlCompiler`, `FormulaColumn`,
`FormulaType`, `FormulaError` and the nodes in FieldType's Domain (`Formula\`), the errors' Italian
texts under `formula.` in errors.it.yaml; `FormulaTest` (grammar, precedence, errors and their
positions, types, SQL) and `FormulaSqlTest` (22 formulas in a generated column of PostgreSQL, the
session in a zone far from UTC). As planned, with these additions and precisions: two more
functions, `text(x)` (a value as a text: a date as 2024-03-12, true or false, a number's digits)
and `is_empty(x)`; `if`'s condition may be any value (whether it has one: a text, whether it is not
empty); `&` reads null as empty; a comparison with `null` is refused (`is_empty()` instead); a
formula has 2,000 characters at most and nests 32 levels at most. A text cannot be a bound
parameter in a generated column's definition: it is written as a literal, its quotes doubled
(PostgreSQL's standard strings, on since 9.1). Then fixed on branch `formula_compile_once`
(2026-12-01, a security review's finding): a condition (of `if`, `is_empty`) was compiled twice and
the types worked out again for every part, so nested conditions took 2^depth steps; each node is now
compiled and typed once (`TypeChecker`'s memo), tested on 31 nested `if`s.

Phase 1 (the `formula` field type) done on branch `formula_field`, merged into `main` on
2026-12-01; no migration. `FormulaFieldType` (FieldType Domain, `isComputed()` on every type,
`SettingKind::Formula`), `FormulaFields` (the fields a formula may read by their widget's kind,
the checks, the generated column with the formulas it reads written in it, the renames),
`FormulaSqlInterface` and `FormulaPreviewInterface` (FieldType Contract; `DbalFormulaPreview`);
`FieldTypeCatalogInterface` gets `isComputed()`, `computedErrors()`, `computedReferences()`,
`renameComputedReference()`; `ComputedFields` (Metadata Application) checks a formula when it is
created or changed, `MetadataUsages` refuses to archive a field a formula reads, the rename rewrites
the formulas, `ComputedFieldChanged` makes the Schema module rebuild the column;
`GeneratedColumnPlanner` (Schema Infrastructure) keeps the generated columns out of DBAL's
comparison and writes them, a signature in their comment (`formula:<sha-256>`, the fields by id: a
rename leaves it). Record: a value given for a formula is refused (`record.value.computed`), the
form shows it disabled, the import does not offer it; the seed export leaves it out. Admin:
**Check** on the new field's form and on the field's page. The package format's `formula` type,
released as 2.8.0 and required. Differences from the plan: a formula is not searchable
in this phase (a text result could be, later); a formula whose expansion (the formulas it reads,
each written where it stands) exceeds 20,000 characters is refused, against formulas reading each
other in a diamond; the preview runs in a savepoint, so a failure leaves the caller's transaction
usable.

Phase 2 (the `rollup` field type) done on branch `rollup_field`, merged into `main` on
2026-12-01; no migration: the plan is complete. `RollupSettings` (Metadata Contract: `source`, `function`, `field`,
`where` as lines "<field> <operator> <value>", `returns`, `decimals`), `FieldDefinitionDto::isFormula()`
and `rollup()` (`isComputed()` covers both; a rollup stores no column); `RollupFieldType`
(FieldType Domain) and `RollupFields` (FieldType Application: the checks against the metadata, a
condition's value checked against its field's rules too; the references, the renames; the
metadata registry reached through a service closure, the registry reading the catalog);
`FieldTypeCatalogInterface`'s computed methods take the object's name, and `renameComputedObject()`
is new; `MetadataUsages` refuses to archive what a rollup of another object reads (a field, the
object); `RenameFieldHandler` and `RenameObjectHandler` rewrite them. `RecordTable::selectList()`
reads a rollup as a correlated subquery (`valueExpression()` for the grid's sorts and filters),
`hydrate()` types it. The Schema module leaves rollups out of the link tables (no table, nothing to
drop or rename). The package format's `rollup` type, released as 2.9.0 and
required. Differences from the plan: the conditions are lines of text
(the admin's list editor, the format's `strings`), not `{field, op, value}` maps; a many-to-many
source is a field of the rollup's own object (its links, through a junction or not); a date field
with a time cannot be rolled up (dates only); `lifecycle.md`'s line about formulas, written in
phase 1 under the renames of an object by mistake, moved under the renames of a field.

Then fixed on branch `rollup_read_permission` (2026-12-01, a security review's finding): a rollup
read the related records whoever read it, so a user who may read the customers but not their
tickets saw their count and sums, and could filter on them. `RecordTable` now gives the rollup no
value (a typed NULL) when someone is signed in who may not read the related object, in the record,
the grid's filters and its sorts; with no one signed in (a command, the system, a workflow in the
worker, which checks its own permissions step by step) it is computed in full.

Chosen by the user on 2026-12-01 from "Proposed next" in [status.md](status.md): the last part of
"an app in a package" (point 2 (d) of status.md's "Next" list: declarative rules, never code).
A package that builds an app needs values derived from others: an invoice's total from its
lines, a line's amount from its price and quantity, a person's full name, the number of a
customer's open tickets.

Two field types, both read-only to users, workflows and imports:

1. **`formula`**: a value computed from the other fields of the **same record**:
   `{price} * {quantity}`, `{first_name} & " " & {last_name}`, `if({paid_on}, "paid", "open")`.
2. **`rollup`**: a value computed from the **related records**: the number of a customer's
   tickets, the sum of an invoice's lines, the latest date of a project's tasks; optionally only
   those that hold a condition (`status = open`).

## What is there already

- **Field types** (`FieldTypeInterface`, FieldType module): each describes its column
  (`ColumnSpec`: a type, a length, a precision), its settings, its widget, its constraints. A
  field may have no column (`FieldDefinitionDto::storesColumn()`: `many_to_many`, a file list):
  every module reading or writing columns skips those.
- **The schema** (Schema module) builds a DBAL `Table` per object (`TableDefinitionFactory`) and
  applies DBAL's comparison to it (`DbalSchemaSynchronizer`), never destructive unless asked. DBAL
  does not describe PostgreSQL's generated columns: a generated column needs statements of its own.
- **The inverse of a relation** is read-only and has no column (the records of another object
  pointing here, shown on the record's page); a `many_to_many` has a link table.
- **Expressions**: none yet. The views' virtual columns join fields with a text template
  (`{first_name} {last_name}`, `ViewDefinitionDto::TOKEN_PATTERN`). The workflows' conditions are
  lists of `{ field, op, value }` with the grid filters' operators (`ConditionEvaluator`); their
  values are `{{ path }}` templates. No arithmetic anywhere; `symfony/expression-language` is not
  installed.
- **Records are soft-deleted** (`deleted_at`) and archived fields keep their column.
- **Renaming** an object or a field rewrites the hand-written views and forms (Lifecycle).
- **The package format** (`fedale/metadata-driven-package-format`, 2.7) lists the field types and
  their settings on its own: a new type is added there too (`FieldTypeCatalogMatchesTheAppTest`),
  and to `translations/field_types.it.yaml`.

## The formula language (decision 2)

A small language of its own, spreadsheet-like, with the views' `{field}` tokens:

```
{price} * {quantity}
round({net} * (1 + {vat_rate} / 100), 2)
{first_name} & " " & {last_name}
if({paid_on}, "paid", if({due_on} < {issued_on}, "late", "open"))
days_between({starts_on}, {ends_on})
```

- **Values**: numbers (`12`, `0.5`), texts (`"open"`), `true`, `false`, `null`, field tokens.
- **Operators**: `+ - * /` and `%` on numbers; `&` joins texts; `= <> < <= > >=`; `and`, `or`,
  `not`; parentheses. A division by zero gives null (decision 8).
- **Functions**: `if(c, a, b)`, `coalesce(a, b, …)`, `round(n, d)`, `floor`, `ceil`, `abs`,
  `min(a, b, …)`, `max(a, b, …)`; `upper`, `lower`, `trim`, `length`, `left(t, n)`, `right(t, n)`;
  `year(d)`, `month(d)`, `day(d)`, `days_between(a, b)`, `add_days(d, n)`; `text(x)`, `is_empty(x)`.
  No `today()` (decision 3).
- **Types**, checked when the field is saved: number, text, boolean, date. A token's type is its
  field's (an integer or a number is a number, a select's value a text, a date with a time a date
  read in UTC); its result's type is the field's own, which sets its column (a number keeps the
  decimals the field declares).
- **Fields it may read**: the object's own fields that have a column, other formulas too (no
  cycle); not passwords, files, relations' labels, many-to-many, rollups.
- **Errors** are told with their position: `Unknown field "prise" at 1:2`,
  `"&" joins texts, {price} is a number`.

It is parsed into a tree (FieldType Domain, framework-free), type-checked against the object,
then **compiled to SQL** for the column (decision 1). Nothing the user typed reaches SQL as text:
the compiler writes every token itself, a number as its digits, a text as a literal with its
quotes doubled.

## Phase 0: the language

- `Formula\Parser` (tokens, precedence, positions), `Formula\TypeChecker` (against the fields of
  an object), `Formula\SqlCompiler` (PostgreSQL, only immutable expressions: what a generated
  column accepts), in the FieldType module's Domain.
- Tests: the grammar, the precedence, every function's types, the errors and their positions, the
  SQL each compiles to (and that PostgreSQL accepts it in a generated column, in the integration
  tests).
- No field type yet, nothing visible: reviewed alone because everything after rests on it.

## Phase 1: the `formula` field type

- **Settings**: `expression` (the formula), `returns` (`number`, `text`, `boolean`, `date`) and
  `decimals` for a number. Changing them is allowed (decision 7).
- **Its column** is a PostgreSQL generated column, `GENERATED ALWAYS AS (…) STORED` (decision 1):
  `ColumnSpec` gets the compiled expression; the Schema module adds such a column with its own
  statement after DBAL's diff, and changes it by dropping and adding it again (its values are
  derived: nothing is lost). PostgreSQL fills it for the existing rows, and keeps it right however
  a row is written (a form, the import, a workflow, a package's seeds, SQL by hand).
- **Read-only**: the form shows it, disabled; a value given for it by the API, the import, a
  workflow or a package is refused ("computed"); the grid shows, filters, sorts it as any field of
  its result's type; a text formula is searchable.
- **Its fields**: a field a formula reads cannot be archived, nor its type changed, while the
  formula reads it (the error names the formula); renaming a field rewrites the formulas that
  read it, as it does the views and the forms.
- **The admin**: the field's form has the formula in a monospaced text area, the object's fields
  listed beside it (a click puts `{field}` in); **Check** shows the errors, or the values it gives
  for the first three records (`SELECT <expression> … LIMIT 3`, nothing written).
- **Console**: `metadata:field:create invoice total formula Total --settings='{"expression": "…", "returns": "number", "decimals": 2}'`; `metadata:field:settings` changes it.
- **Packages**: format 2.8.0, the type and its settings; the formulas are checked when a package is
  validated (their fields exist in the package or in what it requires).
- Docs: field-types.md (the type, the language), admin.md, console.md, packages.md, lifecycle.md.

## Phase 2: the `rollup` field type

- **Settings**: `source` (a relation of another object pointing here, `ticket.customer`, or a
  `many_to_many` field of this object), `function` (`count`, `sum`, `avg`, `min`, `max`), `field`
  (the related records' field it reads: a number for `sum`/`avg`, a number or a date for
  `min`/`max`, none for `count`), `where` (decision 5, optional: conditions on the related
  records, the workflows' `{ field, op, value }` with the grid filters' operators), `decimals`.
- **No column** (decision 4): computed when read, by a subquery on the related records not
  deleted, in the grid's source and in the record's reads; the grid filters and sorts on the same
  subquery; not searchable; shown read-only on the record's page; a workflow reads it in
  `$trigger.record`.
- **Its fields**: the related field and the relation it goes through cannot be archived while it
  reads them; renaming follows.
- **The admin**: the field's form picks the source among the relations pointing here, then the
  function, the field, the conditions.
- **Packages**: format 2.9.0 (or the same 2.8.0 if both phases are released together).
- Docs: field-types.md, views.md (the computed columns of "Not yet" are done by it), packages.md.

## Order

Three phases, each on its own branch, in this order: 0 (the language, alone), 1 (`formula`), 2
(`rollup`). The package format changes in phases 1 and 2, released before the app requires it.

## Decisions (recommended option first)

1. **Where a formula's value lives**: (a) a PostgreSQL generated column (`STORED`): always right
   whoever writes the row, indexable, filtered and sorted as any column, no backfill to write;
   but same-record only, immutable functions only (no "today"), and changing the formula rewrites
   the table (a lock for as long as it takes); (b) computed in PHP on each write and stored in a
   plain column: "today" possible (as of the last write), but stale whenever a row is written
   another way, and a backfill job for every change; (c) computed when read, with no column: always
   fresh, "today" possible, but not indexable, and every grid filters and sorts on the expression.
2. **The language**: (a) a grammar of its own, spreadsheet-like, with the views' `{field}`
   tokens, compiled to SQL; (b) `symfony/expression-language` (`price * quantity`), evaluated in
   PHP: it fits only option (b) of decision 1.
3. **"Today" in a formula**: (a) none (a generated column cannot read the clock); an age or a
   "days late" waits for a read-time kind of field, later; (b) a third kind now, a read-time
   formula, with `today()`.
4. **Where a rollup's value lives**: (a) computed when read (a subquery): always right, nothing
   to keep in step; (b) stored, and recomputed when a related record is written: faster to read,
   but wrong after a write that skips the Record module (an import by SQL, a cascade).
5. **A rollup's conditions**: (a) the workflows' `{ field, op, value }` list; (b) none in the
   first version.
6. **Lookups** (a related record's field shown here, the customer's city on the ticket): (a) not
   in this plan, a later item; (b) a third kind of phase 2.
7. **Changing a formula on a large table**: (a) allowed; the admin says how many records it
   recomputes, and the change runs in one transaction; (b) refused above a number of records,
   except from the console with `--force`.
8. **A division by zero**: (a) null; (b) an error, refusing the record's write.
