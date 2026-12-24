# Plan: dashboards

Status: **approved** on 2026-12-24, with the recommended choices. Phase 1 merged
into `main` on 2026-12-24 (branch `dashboards_phase_1`; see "Phase 1 as delivered"). Phase 2 merged
on 2026-12-24 (branch `dashboards_phase_2`; see "Phase 2 as delivered").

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
6. **Optional**: a periodic refresh, exports, personal dashboards.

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
