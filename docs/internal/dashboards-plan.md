# Plan: dashboards

Status: **approved** on 2026-12-24, with the recommended choices. Phase 1 merged
into `main` on 2026-12-24 (branch `dashboards_phase_1`; see "Phase 1 as delivered"). Phase 2 merged
on 2026-12-24 (branch `dashboards_phase_2`; see "Phase 2 as delivered"). Phase 3 merged on
2026-12-24 (branch `dashboards_phase_3`; see "Phase 3 as delivered"). Phase 4 merged on
2026-12-25 (branch `dashboards_phase_4`; see "Phase 4 as delivered"). Phase 5 goes in two branches: the navigation, the packages and
the translations (merged on 2026-12-25, branch `dashboards_phase_5_integration`; see "Phase
5a as delivered"), then the MCP tools
(merged on 2026-12-25, branch `dashboards_mcp`; see "Phase 5b as delivered").

Asked on 2026-12-24: dashboards made from one or more objects (or forms), interactive, using what
Hotwire and JavaScript offer.

## The idea

A dashboard is a page of tiles, each on an object: number, bar, line or pie chart, table, list of
records. Several objects on one page; filters common to the page (a period, a customer) say for each
object which of its fields they apply to. From a form, which already joins related objects, the
application can propose a first dashboard. Each tile is a Turbo Frame that loads and refreshes on its
own; Stimulus draws the charts, the filters, the dragging; a click on a bar filters the other tiles or
opens the records; the filters live in the URL, so that a view can be sent to someone.

## Phases, a branch each

1. **The base**: the YAML definition (as views and forms), the page, the permissions, the numbers and
   the tables.
2. **Charts and common filters**, with the click through to the records; `aggregate()` extended to
   group by a field of a related record.
3. **A visual editor**: tiles added, dragged, resized, with a preview.
4. **A first dashboard proposed** from an object or a form.
5. **Integration**: the navigation's sections, packages, translations, the MCP tools.
6. **Optional**: a periodic refresh, exports, personal dashboards. The export of a tile's rows: merged
   on 2026-12-25, branch `dashboard_tile_export` (see "Phase 6, export as delivered"). The periodic refresh:
   merged on 2026-12-25, branch `dashboard_refresh`. Personal dashboards, first part: merged on
   2026-12-25, branch `personal_dashboards`.

## Choices (the recommended options)

- Charts drawn with **Chart.js**, through the importmap.
- Created only by who manages the model (`admin.metadata`).
- Seen by the roles chosen for each dashboard; the data always limited to the reader's permissions.
- Refreshed at intervals, not in real time: no Mercure in the image.

## Limits known at the start

- With many records a short cache will be needed, kept apart for each reader's permissions.

## Phase 1 as delivered

- Module `Dashboard`; table `core.dashboard` (migration `Version20270101100000`): the YAML source
  alone, parsed when read. A source a later version no longer reads is empty and closed to every role.
- `DashboardYaml` (the shape), `DashboardAdministration` (what it names, then a trial read of each tile
  for what only the search can tell), `Dashboards` (who sees which), `DashboardTiles` (a tile's
  content, with its reader's rights), `NamesInDashboards` (archiving refused, renames followed).
- `RecordTextsInterface`, new in the Record module's Contract: values, groups and measures as texts.
  The grid's own code was moved to `RecordValueText`, used by both; the names of related records to
  `RecordNames`, used by the MCP server too.
- A deleted role stays in `roles`: taken out, the last one would open the dashboard to everyone.
- The search puts records without a value first going down; a list of the largest makes two searches,
  the records with a value and then the others.
- Not in it: see "Not yet" in [../dashboards.md](../dashboards.md).

## Phase 2 as delivered

- `RecordFilter` and `RecordGrouping` take a `via`, a relation field: the field is then the related
  record's, read by a subquery under the reader's scope (`DbalRecordStore::searchColumn()`). Apart
  from the name, so that a dot in a REST or MCP call means nothing new. `RecordManager` checks both
  fields; whether the related object may be read is the caller's, as for the object itself, and
  without it every value is none.
- Tiles `bar`, `line`, `pie` (`TileChart`), drawn by `dashboard_chart_controller.js` with Chart.js; one
  value for each chart, so one axis. The pie's eight colors are told apart by color-blind readers in
  their order, in both themes: don't reorder them.
- Filters of the page: `PageFilter` (written), `DashboardFilters` (reads the address), `FilterState`
  (their conditions on an object, and the address back). The page and each tile read the address on
  their own, with the same code.
- A filter not offered to a reader still holds when it has a default: the tile is then not available,
  rather than showing more.
- `/d/<name>/tiles/<n>/records?group=`: the records behind a value (`DashboardTiles::behind()`). The grid
  was left alone: its filters can't say everything a tile's can.

## Phase 3 as delivered

- The YAML stays the only source, and the server's checks the only ones. `assets/dashboard/model.js` changes
  it value by value through the `yaml` library's document, so that comments survive;
  `dashboard_editor_controller.js` draws the tiles and the settings, and writes the text through
  `form-editor`'s `write`, which holds the textarea.
- `DashboardCatalogue`: what the editor offers to choose from. A new tile type or operator reaches it
  by itself, with a text under `admin.dashboard.editor`; a new key of a tile needs its control.
- `POST /admin/dashboards/new/preview`: the YAML of a dashboard with the tile alone; the tile's HTML, or 422 with what is
  wrong. It asks for `admin.metadata` and reads with the rights of whoever asks. `new` was already no
  name for a dashboard, so the address clashes with none.
- `_tile_body.html.twig` is shared by the page and the preview, which has no links.
- A new dashboard starts empty; the commented example is under the editor.
- The JavaScript has no automated test (the project has no runner for it): checked by hand in a
  browser. The page, the catalogue, the texts and the preview have functional ones.

## Phase 4 as delivered

- `DashboardProposal` (`ofObject()`, `ofForm()`) gives a YAML, which `/admin/dashboards/new?from=object:<name>`
  or `form:<name>` opens in the editor, with a name no dashboard has. It saves nothing.
- By the types of the fields only: no guess from their names, no look at the records. A number with
  decimals is summed, a whole one averaged (an age or a score has no sum).
- A field with `readGuards` is left out, its tile would be missing for most readers.
- No creation date to go by: the system's columns are not fields, so an object without a date has no line.

## Phase 5a as delivered

- **Navigation**: Metadata knows no dashboard. `NavigationTargetsInterface` (tag
  `app.navigation_targets`) gives it the ids and names of a kind; the item's `dashboard_id` is a foreign
  key, so a deletion takes the item away (migration `Version20270103100000`). `/dashboards` groups them by
  section; the home page skips them, as `/` and `/forms` each show their own kinds.
- **Translations**: `TranslatableTextsInterface` (tag `app.translatable_texts`) adds the keys
  `dashboard.<name>.…`; `LocalizedTextsInterface` reads them. Tiles have no name, so a tile's key is a slug
  of its title. `DashboardTranslations` moves them on a rename or a new title in place and drops
  the orphans. A package's save does not carry a retitled tile's translations: the package has its own.
- **Packages**: `WorkspaceDashboardsInterface` (Dashboard's contract) is what Package and Admin use;
  `DashboardReferences` maps the names to ids and back. The order became workflows, roles, dashboards,
  navigation, the other translations, for the install and the upgrade.
- The format needed a kind, `Dashboard`, and the navigation item `dashboard`: library
  `fedale/metadata-driven-package-format` 2.13.0. The catalog has it since
  2026-12-25.

## Phase 5b as delivered

- Six tools in the module's `UI/Mcp`, with `McpDashboards` for what they share. `list_dashboards` and
  `read_dashboard` are for any caller, through `Dashboards::open()` and `DashboardTiles::show()` as the pages;
  `get_dashboard` (or a proposal, with `from`), `preview_dashboard`, `save_dashboard` and `delete_dashboard`
  ask for `admin.metadata`, the last two also a connection that may change the model.
- The preview is a tool of its own, and reads only: a client may run it without asking, and only the save
  needs the person's yes.
- A filter's value that is none is refused, not passed over as the page does: an assistant would report the
  numbers of every record as those asked for.
- `describe_platform` has a `dashboards` chapter, held to the module's lists by `PlatformGuideTest`, and
  the example package a dashboard.

## Phase 6, export as delivered

- `/d/<name>/tiles/<n>/export.<csv|xlsx>`, the page's filters with it; no permission of its own: whoever
  reads the tile downloads it, as in a grid. `DashboardTiles::sheet()` reads the tile with a limit of 10,000.
- `App\Shared\Spreadsheet\Sheet` writes the files, not gridview's exporters: those guessed what is a number from
  its text, so that "1.234" written in Italian became 1.234 and the code "00184" became 184 in Excel, and
  they stripped what looks like a tag. Fixed in the bundle since (1.14.1), for the grids' own export.
- Left out: the records behind a value (the first 100 on the page), and a number's tile.

## Phase 6, refresh as delivered

- `refresh`, a key of the definition: 1, 5, 10, 15, 30 or 60 minutes (`DashboardDefinition::REFRESHES`), none by
  default. The format library takes it as it is; an application up to 1.1.0 refuses a package with it.
- `dashboard_refresh_controller.js` reloads the tiles' frames one by one, marked `data-quiet`: not dimmed, the
  charts drawn without a movement. Only with the page in view and until paused.
- No cache: the tiles run their queries for each reader at each refresh. To see with many readers.

## Phase 6, personal dashboards, first part

Rules agreed with the user on 2026-12-25: made by who holds `dashboards.personal`, given to no role at
first; seen by their maker only, administrators excluded; on what the maker may read, the editor
and its errors included; 20 each; gone with the member; renames followed, archiving not held back; out of
packages, navigation and translations.

- Table `core.personal_dashboard` (migration `Version20270104100000`), apart from `core.dashboard`: whatever
  reads the workspace's dashboards can't meet them. Its foreign key on the membership deletes them.
- A personal one is a `Dashboard` whose name is its id: `/d/<id>` and its tiles are the others' routes.
- `ReadableMetadata` is the model as far as the user may read it. The editor's services
  (`DashboardFields`, `DashboardCheck`, `DashboardCatalogue`, `DashboardProposal`, `DashboardEditor`) have
  a second instance on it (`app.dashboard.personal.*` in `config/services.yaml`), so what may not be
  read is refused in the words of what is not there, with no check of its own to forget.
- Second part: the sharing, and the copies, below.

## Phase 6, sharing of the personal dashboards

Asked by the user on 2026-12-25; merged the same day, branch `personal_dashboard_sharing`.

- Table `core.personal_dashboard_share` (migration `Version20270105100000`): a member (deleted with the
  membership) or a role by name (`RoleRenamed`, `RoleDeleted` followed).
- `SharedDashboards` is the reader's side, `DashboardSharing` the owner's; the page is
  `/dashboards/mine/<id>/sharing`. The reader opens `/d/<id>`; `Dashboards::open()` finds it.
- Choices of ours: a member is named by email and only one's own roles are offered, since a plain member can't
  list either today; a super admin does not count as holding every role here; no notification, until the one below.

## Phase 6, the notification of a share

Asked by the user on 2026-12-25; merged the same day, branch `dashboard_share_notification`; no migration.

- `DashboardSharing` compares whom the dashboard reaches before and after, and `SharingNotice` notifies the new
  ones, each in their language; who chose none gets the sharer's.

## Phase 6, copies

Merged on 2026-12-25, branch `personal_dashboard_copy`; no migration. It ends phase 6.

- `DashboardCopy` starts one's own from any dashboard one opens (`/dashboards/mine/new?copy=<name or id>`), with only
  what one may read: the source holds more than the page shows, so it is filtered, not checked at saving.
- One's own becomes the workspace's through the administrators' page of a new one (`/admin/dashboards/new?personal=<id>`).

## Several series in a chart

Asked by the user on 2026-12-25; merged on 2026-12-25, branch `dashboard_chart_series`; no migration.

- `split_by` on bars and lines. `DashboardTiles::split()` reads the largest series, then each with the
  aggregate of a tile filtered on it: at most eight, so the Record module is as it was, its checks included.
- "Others" is what the series leave of the whole, for a count or a sum only.
- The records behind one series are at `?group=…&_series=…`: a filter's name can't start with an underscore,
  so no dashboard saved before has one called so.

## Days that move with today

Asked by the user on 2026-12-25; merged on 2026-12-25, branch `dashboard_relative_dates`; no migration.

- `period` is an operator of the tiles' filters alone (`TileFilter::PERIOD`): the Record module's search,
  the REST API and MCP's search do not know it. `DashboardTiles::filters()` makes two filters of it, from
  the first day to before the one after the last, as `FilterState` does of a page's.
- Its values are the `PeriodPreset`s, the same as the page's filters: one list, one set of labels.
