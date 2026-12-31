# A record's history

Every write of a record is recorded: who created it, who changed which field from what to what
and when, through which path, who deleted it. A record's page shows it in its **History** panel,
to whoever may read the record, and as much of it as they may read today.

## What is recorded

A line per write, in the transaction of the write: a write rolled back leaves no line, one that
committed always has its line. Whatever wrote it: a page of the application, an
[import](import.md), a [workflow](workflows.md) (also one that raises no event), a
[package](packages.md)'s records, a console command, the [REST API](api.md).

- **A create**: the values given (the empty ones left out).
- **An update**: the fields it changed, each from its old value to its new one. An update
  changing nothing (the same values written again) leaves no line.
- **A delete**: the delete alone; the record stays in its table, deleted.
- **A deleted record brought back**: that alone, and the relations it lost meanwhile (see
  [Bringing a deleted record back](#bringing-a-deleted-record-back)).
- **A password**: "changed", never a value, not even hashed.
- **A file field**: its files by their names, as they were then.
- **A many-to-many field**: the records linked and unlinked.
- **A [transition](field-types.md#status)**: its name, next to the status's change.
- **Formulas and rollups**: never (computed, they follow their sources).

What a delete changes elsewhere is recorded on each record it touched, named by the record
deleted ("because Acme was deleted"): a relation emptied (`set_null`), a link removed, a record
deleted with it (`cascade`).

Each line names who wrote it (the user signed in, or whoever a workflow ran for) and through
what:

| Path | Shown as |
|---|---|
| A page of the application | in the application |
| An import | by the import of `contacts.csv` |
| A workflow | by the workflow `Welcome`; `Welcome (ROLE_CLERK)` for a step acting as a role |
| A package | by the package `acme/shop 1.0.0` |
| A console command | by the command `record:import` |
| The [REST API](api.md) | by the API, key `Shop sync` (no person: the key wrote it) |
| A [personal token](api.md#personal-tokens--accountapi-tokens) | by the API, token `Monthly report` (its member the author) |
| An [application](api.md#applications-oauth-2--adminapi-apps) a member allowed | by the application `Claude` (its member the author) |
| An assistant through the [MCP server](mcp.md) | by the assistant `Claude` (MCP): the key's, token's or application's name (its member the author, for a token or an application) |
| The [assistant in the application](assistant.md) | by the assistant `claude-opus-5-5`, in the application: the model that answered (its member the author; the reference is the conversation) |
| A delete elsewhere | because `Acme` was deleted |
| Nothing of the above, no one signed in | by the system |

A [portal user](portal.md#in-the-history) is named by their record ("Mario Rossi · Customer
portal"), or as "A Customer portal user" to whoever may not read that record. The line keeps
their `portal:<id>`, so the name follows the record as it is today. The workspace's history
filters on that identifier, not on the name. The API gives both: `actor` (the identifier) and
`actorLabel` (the name).

## The History panel

At the foot of a record's page (`/o/<object>/<id>/edit`), loaded when it shows: the changes
newest first, 20 at a time, **Older changes** for the next ones. Without JavaScript, **Show the
history** opens it as a page of its own (`/o/<object>/<id>/history`).

Each change shows its values as the grid does: an option by its label, a date and a number in
your formats, a related record by its label.

### Who sees what

Whoever may read the record sees its history, as they may read it **today** (see
[Restricting a field](access.md#restricting-a-field)):

- a field you may not read is left out of every change, whatever its restriction was then;
- an update that changed only such fields is left out whole, so that even its time tells
  nothing;
- a related record of an object you may not read shows as "a record you may not see"; one deleted
  since, as "a record deleted since";
- a delete elsewhere names its record only to whoever may read that very record, the field that names it, and every relation
  that may have led to it: "because a record you may not see was deleted" otherwise;
- a field purged since is left out; a field renamed keeps its history.

## Bringing a deleted record back

A deleted record stays in its table with its values, its files and its history. **Deleted records**,
above the object's grid (`/o/<object>/deleted`), lists them, the last deleted first, with when, by
whom and through what; **Bring back** makes one a record like the others again. The link shows once
there are any, to whoever may read and delete the object's records; the page lists those they may
read, and offers the button on those their role may delete.

- **The records deleted with it** by a `cascade` rule come back too: an order with its lines. As
  the deletion, this needs the `delete` permission on their object. One that also belongs to
  another record deleted since stays deleted, and the page says so.
- **It points at a record deleted since**: with `set_null` the field is emptied, as it would have
  been; with `cascade` or `restrict` it is refused ("its Customer, Acme, is deleted too. Bring that
  back first").
- **Records the user may not see are not named**: neither one out of the rows of their role, nor one
  linked through a field restricted for reading, whose field isn't named either.
- **Another record has its values** meanwhile, for fields [unique
  together](field-types.md#rules-common-to-every-type): refused. The value of a single unique field is never taken: it stays reserved.
- **Not undone**: the relations and links of other records that the deletion emptied stay empty
  (their history says what they held), and a [portal](portal.md#an-identity-follows-its-record)
  access that went with the record has to be given again.
- **No workflow runs**, and the values aren't validated again: a field made required since may be
  empty, until the next time the record is saved.

One record at a time, in the application only: neither the API nor the MCP server brings records
back.

## The workspace's history

`/admin/history`, for whoever holds `admin.history` (given on [the roles
page](access.md#the-roles-page--adminroles)), linked as **History** in the admin's sidebar: every write
of the workspace's records, newest first, 50 a page, with the fields each changed (by name),
filtered by object, action, path, person and time, searched by person and path; each line leads
to its record's history (a record deleted since, by its id). The same rules hold as for a
record's panel: the lines of objects you may not read are left out, and so are the updates of
fields you may not read only. A delete elsewhere stays unnamed as on the panel, and no filter or
search on its label finds it.

On the console, [`record:history <object> <id>`](console.md#recordhistory) prints a record's.
Over the REST API, [`GET /api/v1/objects/<object>/records/<id>/history`](api.md#get-apiv1objectsobjectrecordsidhistory)
gives it as its key's role may see it.

## How long it is kept

A year by default (`app.record_activity.keep_days`): schedule
[`record-activity:gc`](console.md#record-activitygc) to delete the older lines. A workspace
deleted takes its lines with it; an object purged (`metadata:purge`), its own.

## Not recorded

Who read what; the changes of the model (objects, fields, views); notes and comments on a record.
The lines are append-only for the application, not tamper-proof for whoever holds the database.
