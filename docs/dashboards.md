# Dashboards

A dashboard is a page of tiles, each on the records of an object: one number, a table of counts and
sums, a list of records. One dashboard may put several objects side by side. It is defined in YAML,
from `/admin/dashboards`, and opens at `/d/<name>`; **Dashboards**, in the sidebar of the Records
pages, lists those one may see.

```yaml
label: Sales
description: The deals of the year       # optional
roles: [ROLE_SALES]                      # optional: every member when omitted
tiles:
  - type: number
    label: Won
    object: deal
    value: sum.amount
    filters:
      - { field: stage, value: won }
  - type: table
    label: Deals by month
    object: deal
    group_by: closed_on
    period: month
    values: [count, sum.amount]
  - type: records
    label: Largest deals
    object: deal
    fields: [name, customer, amount]
    sort: -amount
    limit: 5
    width: 12
```

## Tiles

From 1 to 24, in the order they are written. Every tile takes:

| Key | What it is |
|---|---|
| `type` | `number`, `table` or `records` |
| `label` | Its title |
| `object` | The object whose records it shows, by machine name |
| `filters` | Optional: the records it is about, those every filter holds for ([below](#filters)) |
| `width` | Optional: the columns it takes, of the 12 of the page. By default 3 for a number, 6 for the others. On a narrow screen the tiles go one under the other |

A **number** also takes `value`: `count` (the default), how many records, or `sum`, `avg`, `min` or
`max` of a field, as in `sum.amount`. The sum and the average take a number field, the least and the
greatest a date too.

A **table** has a row for each value of a field, and a last one with the total over every record:

| Key | What it is |
|---|---|
| `group_by` | The field: a select, a status, a yes/no, a relation, a date, or any other with one value. Not a many-to-many, a rollup, tags or a file |
| `period` | For a date: `day`, `week`, `month` (the default), `quarter` or `year`, in the reader's time zone |
| `values` | The columns, written as a number's `value`: `[count]` by default |
| `sort` | `group`, `count` or one of the `values`; `-` in front for descending. By default the largest count first, and for a date the latest period first |
| `limit` | The most rows, 10 by default, 100 at most |

A **records** tile lists some of the records, each linked to its page:

| Key | What it is |
|---|---|
| `fields` | The columns, 10 at most. Not a password or a file |
| `sort` | A field, `-` in front for descending: the records without a value come last. By default the newest first |
| `limit` | The most records, 10 by default, 100 at most |

Dates, numbers, options and related records are written as in the grid, in the reader's language and
[formats](settings.md).

### Filters

Each has a `field`, an `operator` (`eq` when omitted) and a `value`: the operators of the
[REST API](api.md) and of the MCP server's search. `in` takes a list, `between` two values, `empty`
and `not_empty` none. A value is written as the field keeps it: a select's key, a date `2026-12-31`,
a relation's record id.

A value may be a variable, as in the [permissions with conditions](access.md): `$TODAY`, `$NOW`,
`$CURRENT_USER`, `$CURRENT_USER.email`... It has the value of the moment and of the reader: a filter
`{ field: owner_email, value: $CURRENT_USER.email }` shows each reader their own records. Where a
variable has no value, the tile is not available: it never shows more for it.

## Who sees what

- A dashboard is seen by every member of the workspace, or by those holding one of its `roles`; to the
  others it does not exist (404). Whoever manages the model (`admin.metadata`) sees them all.
- Seeing a dashboard gives no right on the records. Each tile is read with its reader's
  [permissions](access.md): only the records in their scope are counted, summed and listed, so
  two readers may see different numbers. An object they may not read, or a field they may not read
  that the tile filters, groups, measures or sorts on, makes the tile "Not available to you"; among
  the `fields` of a list, the column is left out.
- Why a tile is not available is told to whoever manages the model only.
- A role deleted stays in the list of the dashboards naming it, which never open to everyone for it;
  a renamed one is followed. The next time the dashboard is saved, the deleted role must go.

## Writing one

`/admin/dashboards`, for whoever has `admin.metadata`: the YAML editor of the
[forms](forms.md#admin-ui-and-console), with the saved dashboard as its preview, and the objects with
their fields. Saving checks everything and reports every error, by its place: `tiles.2.width` is the
`width` of the second tile. Objects, fields, roles and variables must exist; then each tile is read
once, so that a sum of a text or a date compared with a word is refused here and not met by a reader.

An object or a field a dashboard names can't be [archived](lifecycle.md); renaming one rewrites the
dashboard, whose comments are then lost.

## How it works

The page holds a Turbo Frame for each tile, which loads on its own as it comes into view: a slow tile
holds back no other. The arrow at its top right reads it again. Every tile runs its queries each time
it is shown: nothing is cached.

## Not yet

- Charts, filters shared by the tiles of a page, a click on a row opening its records.
- Grouping by a field of a related record.
- A visual editor, and a first dashboard proposed from an object or a form.
- Dashboards in the navigation's sections, in packages, through the MCP server, from the console;
  translated labels; dates such as "the first day of this month".
