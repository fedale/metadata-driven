# The MCP server

An assistant such as claude.ai, Claude Desktop, Claude Code or another client of the
[Model Context Protocol](https://modelcontextprotocol.io) can connect to a workspace. It can then
list the objects, describe their fields, search and read the records and the dashboards, follow a record's history,
create, change and delete records, move them along their status, and run the manual workflows. It
acts **as whoever connected it**: a member who allowed it, a member's personal token, or an API
key and its role. It sees and does what they may, and nothing else: an object they may not read
is not listed, a restricted field is not in its answers, and a write they may not make is refused.

The same tools serve the [assistant in the application](assistant.md), a chat panel on the
workspace's pages that needs no connection of its own.

It can also **build the application itself** with the person: objects, fields, relations,
statuses, seeds, roles and navigation, written as a draft [package](packages.md), checked, tried
and installed once the person agrees (see [Building the model](#building-the-model)). It can
make small changes to an installed model in place, as the admin pages do: an object or a field
added, a form, a view, a dashboard or a block changed, the navigation arranged, a role's record permissions set (see
[Changing the model in place](#changing-the-model-in-place)).

## Turning it on — `/admin/api-apps`

**The MCP server is off** until an admin turns it on, per workspace. Go to **Applications**, from
the keys page (`/admin/api-apps`, permission `admin.api`), then to **MCP server** at the bottom
of the page. Turned on, the page shows the server's address, `https://<workspace host>/mcp`.
Turned off, `/mcp` answers 404 to every caller.

The server uses the same bearers and rate limit as the [REST API](api.md). It needs nothing more
than a key, a personal token or an application the member allowed.

## Connecting an assistant

### claude.ai and Claude Desktop

1. An admin turns on the MCP server and **Applications** on `/admin/api-apps`. Both switches are
   needed: claude.ai connects through OAuth 2.
2. In claude.ai, open **Settings → Connectors → Add custom connector**. Give it a name and the
   address `https://acme.example.com/mcp`.
3. claude.ai calls the server, gets a 401 that names the metadata of the resource
   (`/.well-known/oauth-protected-resource/mcp`), finds the workspace's authorization server and
   makes itself known. It then opens the workspace's consent page. Sign in and click **Allow**.
   See [Applications (OAuth 2)](api.md#applications-oauth-2--adminapi-apps).

To allow it, the member needs the `api.tokens` permission. The member can take the permission
back on their account page (`/account/api-tokens`), and an admin can revoke the application on
`/admin/api-apps`.

### Claude Code and other clients with a bearer

A client that can send a header can use a personal token (`/account/api-tokens`, acting as the
member) or an API key (`/admin/api-keys`, acting as a role):

```bash
claude mcp add --transport http acme https://acme.example.com/mcp \
  --header "Authorization: Bearer mdp_…"
```

A client without OAuth support can also connect this way. Claude Code supports OAuth as well:
without `--header`, it goes through the consent page as claude.ai does.

## The tools

Every answer is JSON, both as text and as `structuredContent`. A refusal is a tool result with
`isError: true` and a sentence the assistant can act on: no such object, an object or a record
the caller may not read or write, an argument that isn't valid, a bad cursor, a value the record's
validation refuses (by field).

The server checks the arguments against each tool's `inputSchema` before running it: their types,
the required ones, no unknown ones, the limits and the operators.

### Reading

These tools are marked `readOnlyHint: true` and `destructiveHint: false`, so an assistant may call
them without asking.

| Tool | Arguments | Gives |
|---|---|---|
| `list_objects` | none | The objects whose records the caller may read, each with its `name`, `label`, `labelPlural` and `keyType` |
| `describe_object` | `object` | The object and the fields the caller may read. For each field: `name`, `label`, `type`, `required`, `unique`, `computed`, `writeOnly`, `writable` (by this caller), `target` (a relation's object) and `settings` (a select's options, a status's states). This is the same as `GET /api/v1/objects/<object>` |
| `search_records` | `object`, then optionally `query`, `filters`, `sort`, `limit` (1–50, 20 by default) and `cursor` | A page of `records`, the `total` and `next` (a cursor, or `null` on the last page), as [`GET …/records`](api.md#get-apiv1objectsobjectrecords) |
| `aggregate_records` | `object`, then optionally `sum`, `avg`, `min`, `max` (lists of fields), `group_by`, `period`, `query`, `filters`, `sort`, `limit` (1–100, 50 by default) | How many records, and the values asked: the `total` and, by the values of a field, the `groups` ([below](#counts-and-sums)) |
| `get_record` | `object`, `id` | One record, as [`GET …/records/<id>`](api.md#get-apiv1objectsobjectrecordsid) |
| `record_history` | `object`, `id`, then optionally `limit` (1–50, 20 by default) and `offset` | `entries` newest first, and `next`, the offset of the next page or `null`, as [the API's history](api.md#get-apiv1objectsobjectrecordsidhistory) |

A record holds the ids of the records it points at. For the assistant to say who they are without
a call for each, every tool that gives a record adds their `names`, by field and id:

```json
{
  "id": "0198…",
  "values": { "department": "0197…", "skills": ["0196…", "0195…"] },
  "names": { "department": { "0197…": "Sales" }, "skills": { "0196…": "SQL" } }
}
```

- A name is the related record's label field, as in the application's lists.
- Only for the records the caller may read ([conditions](access.md#conditional-permissions)
  included), and whose label field they may read. A record left out may also be deleted, or have no
  name: the answer doesn't tell which. Without any, `names` is not there.
- The rows of a many-to-many field through another object have their own `names`.
- The REST API's records don't have it.

A filter of `search_records` is `{"field": "level", "operator": "eq", "value": "senior"}`. All the
filters must hold. The operators are those of the API:

- `eq`, `neq`, `lt`, `lte`, `gt`, `gte`, `contains`, `not_contains`, `starts_with` and
  `ends_with` take one value;
- `in` takes a list;
- `between` takes two values;
- `empty` and `not_empty` take none.

A field the caller may not read cannot be filtered or sorted on. `sort` is a field's name, with a
`-` in front for descending order (`-amount`); without `sort`, the oldest record comes first. A
cursor works only with the object, filters and sort it came from.

### Dashboards

"How are sales going this quarter?" A [dashboard](dashboards.md) an administrator made answers with the
figures the workspace agreed on.

| Tool | Arguments | Gives |
|---|---|---|
| `list_dashboards` | none | The dashboards the caller may open: `name`, `title`, `description`, `section` of the navigation, the titles of the `tiles`; then the member's [own](dashboards.md#dashboards-of-ones-own), with `personal: true` and an id for `name`, and those shared with them, with `shared_by` |
| `read_dashboard` | `dashboard`, then optionally `filters` (name → value) and `tile` (its number) | The page's `filters` with their value, and what each tile shows: a number's `value`, the `columns` and `rows` of a chart, a table or a list, as texts in the caller's language |

- Each tile is read with the caller's rights, as on its page: only the records in their scope. One they may
  not read is `available: false`, and why is said to whoever holds `admin.metadata` only.
- A filter takes a period (`this_month`, `last_year`...), or two days `2026-01-01..2026-03-31`, one of which
  may be left out; a record's id; one of the `choices`; or an empty text for none. One left out has its
  default. A value that is none is refused, where the page would show every record.
- A tile gives its first 20 rows, and `more: true` when there are others; asked alone with `tile`, all of those
  its page has. `notFilteredBy` names the filters chosen that are not on its object.

### Counts and sums

`aggregate_records` answers "what are the open deals worth, by stage?" in one call, instead of
adding up the pages of `search_records`:

```json
{ "object": "deal", "group_by": "stage", "sum": ["amount"],
  "filters": [{ "field": "closed", "operator": "eq", "value": false }] }
```

```json
{
  "total": { "count": 12, "sum": { "amount": "48000.00" } },
  "groups": [
    { "group": "won", "label": "Won", "count": 7, "sum": { "amount": "30000.00" } },
    { "group": "new", "label": "New", "count": 5, "sum": { "amount": "18000.00" } }
  ],
  "more": false
}
```

- **What counts**: the records the caller may read ([conditions](access.md#conditional-permissions)
  included) that the filters and the search hold for. A field they may not read is refused, whether
  measured, grouped by or filtered on.
- **Values**: `sum` and `avg` take number fields, `min` and `max` dates too; at most 10 in all. The
  records without a value are left out of them (not of `count`); with none, `null`. A number with
  decimals is a string, as in a record; an average keeps up to 6 decimals. A rollup is computed when
  read, and can't be measured.
- **Groups**: any field with one value (a select, a status, a yes/no, a relation, a number, a
  text), not a many-to-many, a rollup, tags or a file. `null` groups the records without one.
  `label` is an option's label or a related record's name, when the caller may read it.
- **Dates** are grouped by `period`: `day` (`2026-03-01`), `week` (`2026-W09`), `month` (`2026-03`,
  the default), `quarter` (`2026-Q1`) or `year`. A date and time falls on the day it is in the
  caller's time zone, given as `timezone`. A period without records is not there.
- **Order**: the largest `count` first, periods in their order; or `sort`: `group`, `count` or a
  value asked (`-sum.amount`: the greatest first).
- `total` is over all the records, whatever the `limit`; `more` says that other groups were left
  out.

### Writing records

These tools are marked `readOnlyHint: false`. Each but `create_record` is marked
`destructiveHint: true`, because it overwrites or removes what was there: a client such as
claude.ai may ask the person before such a call.

| Tool | Arguments | Does |
|---|---|---|
| `create_record` | `object`, `values` | Creates a record and gives it back with its id, as [`POST …/records`](api.md#post-apiv1objectsobjectrecords) |
| `update_record` | `object`, `id`, `values` | Changes the values given, and only those (`null` empties a field), and gives the record back, as [`PATCH …/records/<id>`](api.md#patch-apiv1objectsobjectrecordsid) |
| `transition_record` | `object`, `id`, `field`, `transition` | Takes a transition of a status field, as its button on the page, and gives the record back, as [the API's](api.md#post-apiv1objectsobjectrecordsidtransitionsfieldname) |
| `delete_record` | `object`, `id` | Deletes the record, as [`DELETE …/records/<id>`](api.md#delete-apiv1objectsobjectrecordsid): what a relation set to cascade takes along needs the caller's delete permission too, and a record held by a relation set to restrict is refused |

The values are written as a record reads them, as the [REST API](api.md#writing-records) takes
them: a select's option value, a date `2026-03-01`, a relation the id of its record, a
many-to-many the list of ids. Files cannot be sent: a file field takes only the ids of files the
record already holds.

A write goes through the same pipeline as a page: validation, restricted fields, conditional
permissions, [workflows](workflows.md), [notifications](notifications.md). A personal token or an
application allowed to read only (`records:read`) writes nothing: the tool says so. The record's
[history](history.md) names the path, "by the assistant `Claude` (MCP)", with the member as author
for a token or an application, and no one for a key.

### Workflows

| Tool | Arguments | Gives |
|---|---|---|
| `list_workflows` | `object` | The [manual workflows](workflows.md#manual-workflows) of the object the caller may run: `id`, `name`, `label` (its button), `selection` (`each`, `all` or `null`) and the `inputs` of its form. Reads only |
| `run_workflow` | `workflow`, then `record` (a workflow without selection) or `records` (one with), and `answers` (input name → answer) | Runs it, as its button: `runs`, each with its `id`, `record`, `status` (`completed`, `waiting`, `failed`, `refused`) and `error`. Marked destructive: its steps may write anything |

The caller must hold the workflow's permission (`workflow.<id>.run`, given to the key's role or the
member) and read the records, as on the page. A token or an application allowed to read only runs
none.

### Messages

The [messages between members](messages.md), as the member who connected.

| Tool | Arguments | Gives |
|---|---|---|
| `list_message_recipients` | none | The `members` the person may write to and the `groups` they are in, each with `id` and `name`. Reads only |
| `list_conversations` | optionally `unread` | Their `conversations`, the latest first, each with its last message, and how many are `unread`. Reads only |
| `read_conversation` | `conversation` (an id, or a group's name), then optionally `before` and `limit` (1–100, 30 by default) | Its `messages`, the oldest first, and `next`, the `before` of the earlier page. Reads only |
| `send_message` | `text`, and either `to` (members by name; with `group_name`, a new group) or `conversation` | Sends it in the person's name: the `conversation` and its `url`. Not marked destructive |

- **They take the member's say-so**: a [personal token](api.md#personal-tokens--accountapi-tokens) made with **Messages too**
  (a read-only one only reads), or an application allowed `messages:read` or `messages:write`, besides the
  `records:read` every connection needs. The member holds `messages.use`. A workspace key has no messages.
- **An application has to ask for these scopes itself**: the server doesn't suggest them, and claude.ai asks only
  for those suggested. To an assistant that takes a token, such as Claude Code, give one made with **Messages too**.
- The tools are listed to everyone; without the say-so they answer why they are refused.
- Reading marks nothing as read. The limit is the pages': 30 messages a minute for each member.
- What others wrote reaches the assistant's model. A message could also try to instruct it, as any
  text from others: keep the confirmation of the tools that write.
- The [assistant in the application](assistant.md) has `list_message_recipients` and `send_message` only.

## Building the model

Say to the assistant "Create a CRM with metadata-driven", or pick the **design_app** prompt. The
assistant asks what the application manages, how the records relate, what moves along a status,
who uses it, then sums the model up for the person to confirm. It writes it as a draft package,
checks it, shows what the install would make, and installs it once the person says yes.

| Tool | Arguments | Does |
|---|---|---|
| `describe_platform` | none | How to build: the [package format](packages.md#the-format) in short, every field type and its settings, how [views](views.md), [forms](forms.md), [dashboards](dashboards.md), [blocks](admin.md#your-own-blocks) and [workflows](workflows.md) are written, the JSON Schema of each kind of document, a complete example package (a small CRM, with a view of each kind, a form, a dashboard and two workflows), and, for whoever holds `admin.metadata`, the names the workspace already uses (objects, forms, dashboards, packages installed). Reads only |
| `list_drafts` | none | The caller's drafts: their name, files, size, last change. Reads only |
| `get_draft` | `draft`, then optionally `paths` | A draft's files with their content. Reads only |
| `write_draft` | `draft` (the package's name, `acme/crm`), `files` (path → content, or `null` to remove) | Writes files of the draft, made if new. The workspace is not touched |
| `validate_draft` | `draft` | `valid` and the `problems`, each naming its file and where in it, as [`metadata:package:validate`](packages.md#validating-a-package). Reads only |
| `preview_draft` | `draft` | The whole install, rolled back, as `metadata:package:install --dry-run`: `installable`, what it `would_make` (objects, fields, views, forms, records, roles, dashboards, blocks, sections) or the `problems` the workspace finds (a name it already has). Reads only |
| `install_draft` | `draft`, `samples` (false by default: its [sample records](packages.md#sample-records) too) | Installs it, all or nothing, as any package: listed on the packages page, its roles assigned to no one, its workflows as drafts an admin activates |
| `export_draft` | `package`, then optionally `replace` | A package installed from a draft, written back as a draft of the caller's, to write its next version: its items as the workspace holds them now, its seeds as installed. Gives what was `changed_here` since the install, and the fields and views added by hand to its objects, `left_out`: they are the workspace's, and stay. The workspace is not touched. `replace: true` replaces the draft of that name. Marked destructive |
| `preview_upgrade` | `draft` | What the draft would change in the package installed ([Upgrading a package](packages.md#upgrading-a-package)): `upgradable`, the `changes`, the `conflicts` (each with the workspace's version, `here`, and the draft's, `new`) and the `problems` that refuse it. With neither conflicts nor problems, the whole upgrade is tried and rolled back. Reads only |
| `upgrade_draft` | `draft`, then `choices` when there are conflicts (each `item` of `preview_upgrade` → `here`, the workspace's version, or `new`, the draft's) | Upgrades the package installed to the draft, all or nothing: the `changes` made and the conflicts `kept`. A conflict without a choice stops it, named; there is no choice for all at once. Marked destructive |
| `delete_draft` | `draft` | Deletes the draft; what it installed stays. Marked destructive |

- **Who**: the model's administrators, holding `admin.metadata` (the packages page asks the
  same): an API key whose role holds it, or a member holding it. Writing, previewing and
  installing also need a connection allowed to change the model: a key, a personal token of the
  write scope, or an application allowed `model:write` (see
  [Scopes](api.md#scopes)). Without them, `describe_platform` still answers.
- **A draft is its owner's**: the member's, whatever token or application connects them, or the
  key's. At most 20 drafts each, 200 files and 2 MB a draft, 256 KB a file. A draft lives in the
  workspace's database until it is deleted, an install included: after a
  [reset](workspaces.md#resetting-a-workspace) it can be installed again. It goes with its
  member's account.
- **An export's reach**: only packages installed from a draft; one of an index or a directory has
  an author, whose next version a local one would collide with. Its seeds hold records: whoever
  exports it, or previews its upgrade, must be allowed to read every record of their objects (with
  no [condition](access.md#conditional-permissions)), and their
  [restricted fields](access.md#restricting-a-field). Its roles and workflows come with it, as in
  the export of the packages page.
- **An upgrade's reach**: only a package installed from a draft, as an export. The draft is written
  by whoever upgrades, so it does to the workspace only what they could do there by hand (the
  packages page, which takes an author's package, asks for `admin.metadata` alone): create, change
  or delete the records of an object with that right on it and no condition, those a delete
  cascades to included, and those a migration step copies into; change a role the
  workspace has with `admin.roles`, as on the [roles page](access.md#the-roles-page--adminroles),
  giving it no right they don't hold, but on what the version adds; stop a workflow the
  workspace has, or give it a new draft, with `admin.workflows`. `preview_upgrade` says so among its `problems`.
- **What a trial tells**: an install or an upgrade refused may say that a record is gone, or how
  many share a value. `preview_draft`, `install_draft`, `preview_upgrade` and `upgrade_draft` are not tried, and
  say which object or field stops them, unless the caller may read every record they would look
  at: of a required package's object, when a seed's relation points at it; of an object whose
  fields become unique together, or written while it has such a set or a unique field (and those
  fields); of a field losing an option, or made required or unique; of an object with a
  `restrict` relation to a record the new version deletes.
  The packages page and the console are not concerned.
- **Files**: `package.yaml`, then a directory and a file (`objects/deal.yaml`,
  `seeds/companies.csv`); a document is read only if a pattern of the manifest's `resources`
  matches it, and the manifest's `id` is the draft's name. Files other than YAML and CSV (a seed's
  photos) cannot be sent.

## Changing the model in place

A small change to the installed model needs no package: say to the assistant "Add a due date to
the tasks" or "Put the deals first on the home page". Each tool makes one change, at once, as the
[admin pages](admin.md) make it, and refuses in words what they refuse (a name taken, settings
the field type rejects, a field a view still uses). To build a whole application, a draft package
is still the way: the person sees it before anything changes.

| Tool | Arguments | Does |
|---|---|---|
| `create_object` | `name`, `label`, `plural`, optional `icon`, `key` (`uuid` or `integer`) | Adds an object with its table, form and list. Gives the object back, as every object and field tool does: labels, label field, fields with their settings and restriction, archived fields |
| `update_object` | `object`, optional `label`, `plural`, `label_field` (empty for the default) | Changes its labels, or the field naming its records. Marked destructive |
| `archive_object` | `object`, optional `archived` (`false` restores) | Archives the object or restores it; its records stay. Marked destructive |
| `add_field` | `object`, `name`, `type`, `label`, optional `required`, `unique`, `settings` | Adds a field of a [type](field-types.md) of `describe_platform`, its column made at once |
| `update_field` | `object`, `field`, optional `label`, `settings`, `required`, `unique`, `restricted` (`none`, `write`, `read`) | Changes its label, some settings (the others keep their value), its [rules](field-types.md#changing-the-rules) or its [restriction](access.md#restricting-a-field). Marked destructive |
| `archive_field` | `object`, `field`, optional `archived` | Archives the field or restores it; its values stay. Marked destructive |
| `get_form` | optional `form` | Without one, the forms (name, label); with one, its YAML definition. Reads only |
| `save_form` | `form`, `definition` | Makes the [form](forms.md) or replaces its definition. Marked destructive |
| `delete_form` | `form` | Deletes the form; the records it made stay. Marked destructive |
| `list_views` | `object` | The object's views: kind (`form` or `grid`), name, default, source. Reads only |
| `save_view` | `object`, `kind`, `name`, `source`, optional `default` | Makes the [view](views.md) or replaces its source. Marked destructive |
| `delete_view` | `object`, `kind`, `name` | Deletes the view. Marked destructive |
| `get_dashboard` | `dashboard`, or `from` (`object:<object>`, `form:<form>`) | A [dashboard](dashboards.md)'s YAML definition; or a [first one proposed](dashboards.md#a-first-one-proposed) for the object or the form, with a free name, not saved. Reads only |
| `preview_dashboard` | `definition` | What it would show the caller, tile by tile, or everything wrong with it by its place. Saves nothing. Reads only |
| `save_dashboard` | `dashboard`, `definition` | Makes the dashboard, or replaces its definition; gives its address. Marked destructive |
| `delete_dashboard` | `dashboard` | Deletes the dashboard, its translations and its place in the navigation. Marked destructive |
| `list_blocks` | none | The [blocks](admin.md#blocks--adminblocks) of the pages, the workspace's (`own`) and the application's: `label`, `type`, `places` (area and region), `used_by` (the forms and texts that place it); then the `pages` a menu may open. Reads only |
| `get_block` | `block` | The YAML definition of a block of the workspace, and its `places`. Reads only |
| `preview_block` | `definition`, optional `role`, `block` (the one it would replace) | What it would show the caller, or a member of that role alone: a menu's links, a text's parts, a tile's title; or everything wrong with it by its place. Saves nothing. Reads only |
| `save_block` | `block`, `definition` | Makes the block, or replaces its definition; gives its `places` and the address of the layout page. Marked destructive |
| `delete_block` | `block` | Deletes the block and its translations, and takes it out of every region; refused while a `{block:name}` places it. Marked destructive |
| `get_navigation` | none | The home page's sections in order, each with what its items open, the hidden objects, and those in no section. Reads only |
| `change_navigation` | `action`, then `section`, `name`, `label`, `target`, `position` as the action needs | One change of the [navigation](admin.md#navigation--adminnavigation): `add_section`, `relabel_section`, `move_section`, `delete_section`, `add_item`, `move_item`, `remove_item`, `hide_object`, `show_object`. Gives the navigation back. Marked destructive |
| `list_roles` | none | Each role: its record permissions by object, those with conditions, its other permissions, the roles it includes, whether the caller may change it. Reads only |
| `save_role` | `role`, optional `description`, `records` (object → actions) | Makes the role, or sets the record actions it gives on the objects named, exactly those listed. Marked destructive |

- **Who**: the model's administrators, holding `admin.metadata`, as the admin pages ask; for the
  roles, whoever manages them, holding `admin.roles`. Changing anything also needs a connection
  allowed to change the model, as for the drafts: a key, a personal token of the write scope, or
  an application allowed `model:write`. A read-only connection reads (`get_form`, `list_views`,
  `get_dashboard`, `preview_dashboard`, `list_blocks`, `get_block`, `preview_block`, `get_navigation`, `list_roles`).
- **Names, not ids**: an object, a field, a form, a section by its name; what an item of the
  navigation opens as `object:<object>`, `form:<form>`, `view:<object>/<grid view>` or
  `dashboard:<dashboard>`. Positions count from 0.
- **A role** changes as on the [roles page](access.md#the-roles-page--adminroles): only one giving
  nothing more than the caller holds, nor held by someone who does (`ROLE_SUPER_ADMIN` never), and
  only with record actions the caller holds with no condition. Its other permissions, the roles it
  includes and its conditions stay: those, and assigning roles to people, are done on the admin
  pages.
- **Forms name by name**: `save_form` takes the definition as `get_form` gives it, its objects and
  relations by name (`object: deal`), where a package's form has their ids (`acme.deal`). So do the dashboards and the blocks, their roles included.
- **A dashboard** can't be on a field the caller may not read, as on its admin page.
- **A block made here is in no region**: a person places it on [**Blocks → Layout**](admin.md#blocks--adminblocks), whose address
  `save_block` gives. One already in a region changes at once, for everyone.
- **Not here**: the layout of the blocks, renaming an object or a field, the translations, the search settings, the fields
  unique together, the conditions of a field, which need a look at the page: the admin pages make
  them. Purging an archived object or field, which cannot be undone, is done from the console only
  ([`metadata:purge`](console.md#metadatapurge)).

## The prompts

| Prompt | Arguments | Gives |
|---|---|---|
| `design_app` | `about`, optional: what the application is for | The steps to build an application with the person: read `describe_platform`, ask the questions (records, relations, statuses, roles, home page, records to start with), sum up, draft and validate, preview, and install only once the person agrees |

## The resources

An assistant may attach these to a conversation:

| Address | Holds |
|---|---|
| `metadata-driven://objects/<object>` | The object and its fields, as `describe_object` (`resources/list` gives one for each object the caller may read) |
| `metadata-driven://objects/<object>/records/<id>` | A record, as `get_record` (a template: `resources/templates/list`) |
| `metadata-driven://platform` | `describe_platform`'s answer |

An address the caller may not read, or one that doesn't exist, gets the error `-32602` with the
address in `data.uri`.

## The protocol

The server speaks **JSON-RPC 2.0 over Streamable HTTP**. Each message is one `POST /mcp` that
gets one JSON answer. There are no sessions, no server-sent events and no batches. `GET` and
`DELETE` get 405. A notification gets 202 with no body. A request whose `Origin` is not the
workspace's own gets 403, which protects against DNS rebinding.

Two eras of the protocol are served at the same address:

- **2026-07-28**, the current revision. There is no handshake. Each request carries its revision
  and the client's capabilities in `params._meta` (`io.modelcontextprotocol/protocolVersion`,
  `io.modelcontextprotocol/clientCapabilities`), and the headers `MCP-Protocol-Version`,
  `Mcp-Method` and `Mcp-Name` repeat the body: a header that is missing or doesn't match gets 400
  with error `-32020`. Another revision named in `_meta` gets 400 with `-32022` and the supported
  ones. The client asks `server/discover` for the server's capabilities. Every result carries
  `resultType: "complete"`, and the lists and reads carry `ttlMs` and `cacheScope`.
- **2025-11-25, 2025-06-18 and 2025-03-26**, the revisions with `initialize`. The server answers
  `initialize` with the revision asked for, or 2025-11-25 if it doesn't speak the one asked for.
  It gives no session id. `ping` works. `MCP-Protocol-Version` is checked on the requests after
  `initialize`, and 2025-03-26 is assumed when it is missing.

A request carrying `_meta` belongs to 2026-07-28, as does one whose `MCP-Protocol-Version` says
so. Any other request belongs to the earlier revisions.

| Method | Answer |
|---|---|
| `initialize` | Before 2026-07-28 only: the revision, the capabilities (`tools`, `resources`, `prompts`), `serverInfo` (its `title` is the workspace's name, its `version` the [application's](releasing.md)) and `instructions` |
| `server/discover` | 2026-07-28 only: the supported revisions, the capabilities, the instructions |
| `tools/list`, `tools/call` | The tools above |
| `resources/list`, `resources/templates/list`, `resources/read` | The resources above |
| `prompts/list`, `prompts/get` | The prompts above; an unknown one, or a required argument missing, gets `-32602` |
| `ping` | Before 2026-07-28 only: `{}` |

An unknown method gets `-32601`, with status 404 under 2026-07-28. An unknown tool gets `-32602`.

## Limits

Every request to `/mcp` counts against the caller's rate limit, the same as the
[REST API's](api.md#limits): `app.api.rate_limit` (600 by default) requests a minute per key, per personal token
and per member for an application. Every answer carries `RateLimit-Limit` and
`RateLimit-Remaining`, and beyond the limit the answer is a 429 with `Retry-After`. A page of
records holds 50 at most.
