# Dashboards

A dashboard is a page of tiles, each on the records of an object: one number, a chart, a table of
counts and sums, a list of records. One dashboard may put several objects side by side, and filter
them together. It is defined in YAML,
from `/admin/dashboards`, and opens at `/d/<name>`; **Dashboards**, in the sidebar of the Records
pages, lists those one may see.

```yaml
label: Sales
description: The deals of the year       # optional
roles: [ROLE_SALES]                      # optional: every member when omitted
refresh: 5                               # optional: an open page is read again every 5 minutes
filters:                                 # optional: chosen by the reader, for every tile
  - { name: period, type: period, label: Closed, fields: { deal: closed_on }, default: this_year }
  - { name: customer, type: record, object: customer, label: Customer, fields: { deal: customer } }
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
  - type: bar
    label: Amount by city
    object: deal
    group_by: customer.city
    value: sum.amount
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
| `type` | `number`, `bar`, `line`, `pie`, `table` or `records` |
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
| `group_by` | The field: a select, a status, a yes/no, a relation, a date, or any other with one value. Not a many-to-many, a rollup, tags or a file. A field of a related record is named through the relation: `customer.city` ([below](#fields-of-a-related-record)) |
| `period` | For a date: `day`, `week`, `month` (the default), `quarter` or `year`, in the reader's time zone |
| `values` | The columns, written as a number's `value`: `[count]` by default |
| `sort` | `group`, `count` or one of the `values`; `-` in front for descending. By default the largest count first, and for a date the latest period first |
| `limit` | The most rows, 10 by default, 100 at most |

The charts draw one value for each value of a field: **bar** as bars, **line** along the periods of a
date, **pie** as the parts of a whole.

| Key | What it is |
|---|---|
| `group_by`, `period` | As a table's. A line takes a date only |
| `split_by` | Optional, for bars and lines: a second field, not a date, whose values are a series each ([below](#several-series)) |
| `value` | One value, written as a number's: `count` by default. Not a date; for a pie, `count` or a `sum` |
| `sort` | For bars, as a table's. By default the largest first |
| `limit` | The most bars (12 by default, 50 at most), points (12, 100) or slices (6, 8) |

- Along a date, a line and the bars (unless they have a `sort`) show the latest periods in the order
  of time, those without records too: zero for a count or a sum, a gap for the others.
- What a pie's slices leave out is one more slice, "Others". Where some value is below zero, the
  values are shown without the drawing.
- The slices of a select or a status with fewer than 8 options keep their color whatever is filtered.
- The same values are in a table: under "Values" for bars and lines, next to a pie as its legend. The
  records without a date are there only.

#### Several series

`split_by` divides each bar, or draws a line, for each value of a second field: the amount by month, and in
each month by stage.

```yaml
  - type: bar
    label: Amount by month and stage
    object: deal
    group_by: closed_on
    split_by: stage
    value: sum.amount
```

- The bars of a count or a sum are stacked, their parts adding up to the whole; those of an average, a
  least or a greatest, or with values below zero, are side by side. Lines are never stacked.
- The six largest series are drawn, and the rest of a count or a sum is one more, "Others"; a select or a
  status with fewer than 8 options has them all, in their order, each with the same color whatever is filtered.
- The legend is above the drawing. The table under "Values", and the file downloaded, have a column for each
  series and one for the whole. A part of a bar, a point, or its cell in the table opens its records.
- The field may be one of a related record, as `customer.city`.

A **records** tile lists some of the records, each linked to its page:

| Key | What it is |
|---|---|
| `fields` | The columns, 10 at most. Not a password or a file |
| `sort` | A field, `-` in front for descending: the records without a value come last. By default the newest first |
| `limit` | The most records, 10 by default, 100 at most |

Dates, numbers, options and related records are written as in the grid, in the reader's language and
[formats](settings.md).

### Fields of a related record

`customer.city` is the city of the customer the record points at, through its relation field
`customer`: in `group_by`, in `split_by`, in the `field` of a filter, and in the fields of a filter of the page. One
relation at most, and not a many-to-many. A record pointing at none, or at one its reader may not see,
is among those without a value.

### Filters

Each has a `field`, an `operator` (`eq` when omitted) and a `value`: the operators of the
[REST API](api.md) and of the MCP server's search. `in` takes a list, `between` two values, `empty`
and `not_empty` none. A value is written as the field keeps it: a select's key, a date `2026-12-31`,
a relation's record id.

A value may be a variable, as in the [permissions with conditions](access.md): `$TODAY`, `$NOW`,
`$CURRENT_USER`, `$CURRENT_USER.email`... It has the value of the moment and of the reader: a filter
`{ field: owner_email, value: $CURRENT_USER.email }` shows each reader their own records. Where a
variable has no value, the tile is not available: it never shows more for it.

On a date, the operator `period` keeps the records of days that move with today:

```yaml
    filters:
      - { field: closed_on, operator: period, value: this_month }
```

Its values are those of a [period of the page](#filters-of-the-page), but two dates: `last_30_days`, `this_quarter`,
`next_7_days`... The days are those of the reader's time zone at the moment the tile is read. Where a filter of the page is on the
same date, a record must pass both.

## Filters of the page

Up to 8 `filters`, above the tiles: their reader chooses, and every tile follows at once. The choices
are in the page's address, so that a view can be sent to someone, who sees it with their own rights.

| Key | What it is |
|---|---|
| `name` | Its name in the address: lowercase letters, digits and underscores. Not `name`, `number` or `group`, nor ending with `_from` or `_to` |
| `type` | `period`, `record` or `choice` |
| `label` | Its title |
| `fields` | For each object, the field it is on: `{ deal: closed_on, ticket: opened_at }`, or `{ deal: customer.city }` through a relation |
| `object` | For a `record`: the object whose records are chosen; the fields are relations with it |
| `default` | For the others, optional: the value until another is chosen |

- A **period** is on dates: `today`, `this_week`, `last_week`, `this_month`, `last_month`,
  `this_quarter`, `last_quarter`, `this_year`, `last_year`, `last_7_days`, `last_30_days`,
  `last_12_months` (whole months, this one included), `next_7_days`, `next_30_days`, or between two
  dates, both included. The last and the next days include today. The days are those of the reader's
  time zone; the weeks start on Monday.
- A **choice** is among the options of a select or a status, or yes and no (`true`, `false`).
- A tile on an object the filter does not name is not filtered, and says so at its foot.
- A filter on nothing its reader may read is not offered. A value that is none (an option gone, a
  record they may not see) filters nothing, and the control shows it.

## Refreshing by itself

With `refresh`, an open dashboard reads its tiles again every so many minutes: 1, 5, 10, 15, 30 or 60.
Without it, only when it is opened, or by the round arrow of a tile. The page says how often it does, with a
button to **pause** it until resumed.

- Only the values change: the page doesn't reload, and the filters chosen, the values left open and the place on
  the page stay.
- The tiles are read one after the other, those already shown only, each with its reader's rights of the moment.
- Nothing is read while the page is in a tab not in view; back in it after its time, the tiles are read at once.
- A tile that can't be read, the network gone for a moment, keeps its values until the next time. A tile
  whose download menu is open waits for the next time too.

## The records behind a value

A click on a number, a bar, a point, a slice, or the name of a table's row opens the records it counts,
under the same filters: the first 100, the newest first, each linked to its page. The name of the
object at a tile's foot opens all of the tile's.

## Downloading the rows of a tile

The arrow down at a tile's top right downloads its rows, for **Excel** or as **CSV**, under the filters of
the page. A tile with one number has none.

- The columns and the order are the tile's, the rows are all of them: a tile of the ten best customers gives
  every customer, the best first; a pie, every slice, none joined under "Others". 10,000 rows at most; a list with
  more says so in the menu.
- The numbers are plain numbers, with a point and no thousands separator in a CSV, whatever the reader's
  formats; dates, periods and options are written as on the page. The row of the total is left out.
- With the reader's own rights, as the tile: only the records in their scope and the columns they may read.
- In a CSV, a text a spreadsheet would run as a formula (`=…`) gets an apostrophe before it.

## Who sees what

- A dashboard is seen by every member of the workspace, or by those holding one of its `roles`; to the
  others it does not exist (404). Whoever manages the model (`admin.metadata`) sees them all.
- Seeing a dashboard gives no right on the records. Each tile is read with its reader's
  [permissions](access.md): only the records in their scope are counted, summed and listed, so
  two readers may see different numbers. An object they may not read, or a field they may not read
  that the tile filters, groups, measures or sorts on, a related record's included, makes the tile "Not available to you"; among
  the `fields` of a list, the column is left out.
- Why a tile is not available is told to whoever manages the model only, and to the owner of a
  [dashboard of their own](#dashboards-of-ones-own).
- A role deleted stays in the list of the dashboards naming it, which never open to everyone for it;
  a renamed one is followed. The next time the dashboard is saved, the deleted role must go.

## Writing one

`/admin/dashboards`, for whoever has `admin.metadata`. The page has two tabs on the same dashboard, a
change in one is in the other: **Visual**, and the YAML editor of the
[forms](forms.md#admin-ui-and-console). Under them, the objects with their fields, and an example.
Without JavaScript there is the YAML alone.

A new one starts empty, or from a [proposal](#a-first-one-proposed).

In the **Visual** tab:

- **Add a tile** adds one at the end. A click on a tile, or its pencil, opens its settings: the type,
  the object, the fields, the order, the filters, each chosen from what the object has. Changing the
  type keeps what the new one takes too; changing the object starts from its own fields.
- A tile is dragged by its grip, and made wider or narrower from its right edge. The arrows and the
  width in its settings do the same, from the keyboard or on a touch screen; there are also the
  buttons that duplicate it and remove it.
- **Title, roles, refresh and filters** has what is of the page. The name of a filter is its name in the address.
- Each tile shows what it will, with the rights of whoever writes, a moment after the last change, or
  what is wrong with it. The filters of the page are not applied, and nothing is saved until **Save**.
- **Undo** takes back the last changes, one by one.
- The comments of the YAML and the keys not touched stay as they are; the spaces are set as Format does.
  A comment above the first tile belongs to the list, and does not follow that tile.
- A YAML with an error, or whose tiles are not a list, is corrected in its own tab first.

Saving checks everything and reports every error, by its place: `tiles.2.width` is the
`width` of the second tile. Objects, fields, roles and variables must exist; then each tile is read
once, so that a sum of a text or a date compared with a word is refused here and not met by a reader.

### A first one, proposed

**Propose a dashboard**, on the admin page of an object or of a form, or **Start from** above a new
dashboard, opens the editor with a first dashboard to change as one likes. Nothing is saved until
**Save**. It is made from the types of the fields and their order, not from the records:

- a number: how many records, and up to two of its number fields: the sum of one with decimals,
  taken for an amount, the average of a whole one;
- a line along the first date; a pie for each of the first two selects, statuses or yes/no (bars from 8
  options on); bars by the first related record. The line and the bars by related record draw the first sum,
  where there is one;
- the latest records, with their first five fields;
- filters on the first date, the first related record and the first select or status.

From a **form**, the fields are those it shows and the computed ones. For up to four objects of
its sections there are also how many records, where a section takes several, and up to two charts; the
filters hold for the first level of sections too, through their relation.

The system's fields and those [only some may read](access.md) are left out. No role is set: every
member sees the dashboard, each with their own rights, unless roles are chosen. The titles are in the language of whoever asks for the proposal.

## Dashboards of one's own

A member with the permission `dashboards.personal` makes dashboards for themselves, without managing the
model. No role gives it at first: add it on the [roles page](access.md#the-roles-page--adminroles), under
**Other permissions**. It is a base permission: a workspace made before it existed gets it at the next
`symfony console access:sync`, run in each workspace (`workspace:run --all -- access:sync`).

- They are on the **Dashboards** page, under **Mine**, with **New personal dashboard** above; at most 20 in a
  workspace. Each opens at `/d/<id>`, with its filters, exports and refresh as any other.
- **Only their owner sees them**, and whom they [share them with](#sharing-one). To anyone else, administrators
  included, they do not exist (404).
- They are written in the same editor, from nothing or from an object, but it knows only what the
  member may read: the objects, the fields and the relations they may not are not offered, and naming
  one says that it does not exist, as for one that does not. There is no `roles` key.
- An object or a field one names can still be archived, and a right taken away: the tile is then "Not
  available to you", and the dashboard is saved again once the tile no longer names it. A rename is
  followed, as in the others. Whoever changes the model is told of neither.
- They are no part of the workspace's model: not in packages, the navigation, nor the translations. An
  assistant connected as the member reads them, and changes none.
- Without the permission they are kept, but not seen until it is given back. They are deleted for good when
  the member leaves the workspace or their account is deleted, and by a
  [reset](workspaces.md#resetting-a-workspace) of the workspace.

### Copying a dashboard

**Copy to mine**, on the page of any dashboard one sees, opens the editor with a copy to change; nothing is
saved until **Save**. It stands alone: later changes to the other do not reach it.

The copy holds only what one may read. The tiles on anything else are left out, and the page says how
many; so are the columns and the filters. Its roles, its comments and its translations do not come along: the
texts are copied in the language of whoever copies. The filters of a tile do come along, and the
editor shows them: whoever copies a tile sees what it counts.

### Making one the workspace's

**Make it the workspace's**, on the page of a dashboard of one's own, for whoever manages the model
(`admin.metadata`): the [administrators' editor](#writing-one) opens with it, to choose its name and its `roles`,
every member seeing it without any. Saved, it is a new dashboard of the workspace; one's own stays as it
is, with whom it is shared. Someone else's is copied first.

### Sharing one

**Share**, on the page of a dashboard of one's own or in its editor, lists whom it is shared with, adds a member
or a role, and stops at any time; 50 of them at most.

- They find it on the **Dashboards** page, under **Shared with me**, with the name of who made it, and may open
  it, filter it and download its rows. They can't change it, nor share it further, and need no
  permission of their own.
- **It gives no right on the records.** Each tile is read with the rights of who looks at it, as in any
  dashboard: two people may see different numbers, or a tile "Not available to you". The titles and the
  description, though, are read by everyone it is shared with, as they were written.
- A member is added by the email they sign in with: who the others are is not listed, for it may not be for every member to know.
  The roles offered are those one holds; who manages the roles (`admin.roles`) chooses among all of them.
- A role reaches whoever holds it, assigned or through a role containing it, whoever gets it later included.
  A super admin sees what is shared with them or with a role assigned to them, not with every role.
- Whoever it reaches for the first time gets a [notification](notifications.md) with a link to it: the member added, or
  every member holding the role; not who could open it already, nor who gets the role later.
- Deleting the dashboard, or its owner leaving the workspace, takes it from everyone; so does taking
  `dashboards.personal` away from its owner, until it is given back. A role renamed is followed; one deleted, or a member who leaves,
  is no longer among them.

## With the rest of the workspace

- **In the navigation**: a section of the [navigation](admin.md#navigation--adminnavigation) lists
  dashboards too. They are on the **Dashboards** page, under the section's title and in its order, those
  in no section last, under **Other**; the home page does not repeat them. Being listed gives no right
  to see one.
- **In a block**: a tile can be shown on other pages, in the sidebar, around the content, in a text or in a
  form, to whoever may see it here: see [Blocks](admin.md#your-own-blocks). When the tile's title changes,
  the block follows.
- **Translated**: the title, the description, the titles of the tiles and of the filters are among the
  labels of [Translations](i18n.md#keys), under `dashboard.<name>`. A tile's key comes from its title:
  changing the title in the editor keeps the translations, to be checked again; deleting the tile, or the
  dashboard, removes them.
- **In a package**: a dashboard travels with the objects it shows, the roles that see it and its
  translations, and is upgraded with them: see [Packages](packages.md#dashboards).

- **With an assistant**: one connected through the [MCP server](mcp.md#dashboards), or the
  [assistant in the application](assistant.md), reads the dashboards its member may open, and for whoever
  has `admin.metadata` proposes, previews, saves and deletes them.

An object or a field a dashboard names can't be [archived](lifecycle.md); renaming one rewrites the
dashboard, whose comments are then lost.

## How it works

The page holds a Turbo Frame for each tile, which loads on its own as it comes into view: a slow tile
holds back no other. A filter loads the frame around them all again, and leaves the controls alone.
The charts are drawn in the browser by Chart.js, loaded where there is one. The round arrow at a tile's top right reads it again. Every tile runs its queries each time
it is shown, by a [refresh](#refreshing-by-itself) too: nothing is cached, so choose an interval as long as the
records allow.

## Not yet

- Dashboards written from the console; dates such as "the first day of this month" in a tile's own filters.
