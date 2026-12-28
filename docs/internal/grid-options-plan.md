# Plan: the grids' options, for the app, a workspace and an object

Status: **approved** on 2026-12-28, with the recommended choices. Phase 0 is done
(gridview-bundle 1.16.0); phase 1 is done;
phase 2 is done.

The aim: the options of gridview-bundle set from the pages, at three levels, the specific one
winning over the general one. Decided by the user (2026-12-28):

- every option that can be configured is offered, not a selection;
- a value a **view** declares wins over its object's: it is more specific;
- the app's level only gives **defaults**. It locks nothing.

## The levels

The first level that has a value wins, option by option:

| | Level | Set where | Kept as |
|---|---|---|---|
| 1 | View | its definition (YAML, or the visual editor) | the view's metadata |
| 2 | Object | the grid's settings, from its page | workspace's tenant, scope `grid:record_<object>` |
| 3 | Workspace | `/admin/settings/grids` (new) | workspace's tenant, scope `global` |
| 4 | App | `/console/settings/grids` (new) | tenant 0, scope `global` |
| 5 | Code | `config/packages/`, `RecordGridFactory` | |

What a user picks for themselves on the grid (`?view=`, `?per-page=`, the columns shown) still comes
before all of them, within what the levels offer.

An object belongs to a workspace, so the app has no level per object.

## What there is to build on

- Levels 2 to 4 are what `ScopedSettingsResolver` (setting-bundle) already does: the workspace's
  chain first, then tenant 0's. `SettingsWorkspaceProvider` gives the workspace, or 0 on the console.
- `UiSettingsResolver` (gridview-bundle) applies the values to a grid; its modal is on the
  record grid's page, behind `admin.metadata`. `RecordGridDescriptors` declares the grids.
- A new option is one class (`AbstractUiSetting`), found by autoconfiguration.

What is missing:

1. One setting exists, the renderer, and it is offered only where a grid maps more than one: here,
   the views with a board. On every other grid the modal has nothing to set.
2. The modal writes to the current workspace only. The app's level is reached only through
   `/console/settings/stored` and `setting:scoped:set`.
3. Settings are choices only: no yes/no, no number, no list.
4. The page sizes do not go through the options (`GridviewBuilder` merges them apart), so no setting
   reaches them.
5. Settings win over everything the code passes, so also over a view's own values.
6. A view that is not the default has a grid id of its own (`record_pet__board`), so it does not
   inherit its object's values. The default view shares the object's id, so the two cannot be told apart.
7. The settings apply to every grid with an id: a value for the app would also reach the activity
   log and the console's log, which are not records.

## The options

One catalogue, for every level. **W/A** is the workspace and the app.

| Setting | Option | Values | W/A | Object | View |
|---|---|---|---|---|---|
| `page_size` | `pagination.defaultPageSize` | 1 to 500 | yes | yes | `page_size`, as today |
| `page_sizes` | `pagination.pageSizeOptions` | up to 10 numbers, 1 to 500 | yes | yes | yes |
| `renderer` | `display.renderer.default` | table, cards, list; board where the view has one | yes, no board | yes | yes; `board.default`, as today |
| `renderers` | `display.renderer.map` | which ones the user may switch to | yes | yes | yes |
| `show_thead` | `display.showThead` | yes/no | yes | yes | yes |
| `filters_in_header` | `behavior.filterControls.inHeader` | yes/no | yes | yes | yes |
| `filter_inline_clear` | `behavior.filterControls.inlineClear` | yes/no | yes | yes | yes |
| `filter_clear` | `behavior.filterControls.clear` | the bundle's modes | yes | yes | yes |
| `filter_auto_bar` | `behavior.filterControls.autoBar` | automatic, yes, no | yes | yes | yes |
| `filter_choices_from` | `behavior.filterControls.choiceControlsThreshold` | 0 to 1000 | yes | yes | yes |
| `pagination_mode` | `behavior.pagination.mode` | numbered, infinite scroll | yes | yes | yes |
| `page_select` | `behavior.pagination.pageSelect` | yes/no | yes | yes | yes |
| `page_select_from` | `behavior.pagination.pageSelectThreshold` | 2 to 1000 | yes | yes | yes |
| `reorder_columns` | `behavior.reorderColumns` | yes/no | yes | yes | yes |
| `responsive` | `behavior.responsive` | yes/no | yes | yes | yes |
| `use_turbo` | `behavior.useTurbo` | yes/no | yes | yes | yes |
| `max_query_length` | `behavior.maxQueryLength` | 1000 to 8000 | yes | yes | yes |
| `show_title`, `show_search`, `show_saved_searches`, `show_columns_menu`, `show_export`, `show_summary`, `show_page_size` | a token of `display.layout` | yes/no each | yes | yes | yes |
| `empty_text` | `display.emptyText` | a text per language | yes | yes | yes |
| `caption` | `display.caption` | a text per language | no | yes | yes |

Notes:

- **`show_*`** take a token out of the layout or leave it in its place; the order of the toolbar
  stays the code's. Hiding is not a permission: a hidden export still answers at its URL.
- **`renderers`**: cards and list are not mapped on the record grids today. They are drawn by the
  bundle, but have never been tried here with the app's columns (files, relations, badges).
- **`responsive`** folds only the columns with a `priority`, and no record grid gives one: turned on
  alone it only adds a horizontal scroll. The grid gives one by position (the first
  column never folds, the last folds first), unless the view's column has its own `priority`.
- **`pagination_mode`**: infinite scroll works on the table only; elsewhere the bundle ignores it.
- **`use_turbo`** off reloads the page at each filter and shows the submit button. The modal then
  has no frame to refresh after a save: it must reload the page.
- **`page_size`**: today the grids' `maxPageSize` is 100, while a view may ask for up to 500. As the
  code reads, such a view is cut to 100. The cap becomes the largest size in use, never
  over 500 (`GridViewDto::MAX_PAGE_SIZE`). To confirm with a test first.

### Not offered, and why

"Every option" stops where a value would break the page, or do nothing on a record grid:

| Option | Why |
|---|---|
| `integration.*`, `formName`, `crudMode`, `formTheme`, `crudTemplate`, `addLabel` | Wiring between code and routes; the records' forms are pages of the app, not the bundle's |
| `display.layout` as free text, `templates`, `slots`, `attrs`, `attributes.*` (CSS classes) | Need the templates and the stylesheet to match; `show_*` covers the use |
| `display.theme` | The other themes need a CSS framework the app does not ship |
| `display.title` | The object's plural label, already editable and translated |
| `behavior.globalSearch` | The fields searched are already set in the object's metadata |
| `showTfoot` | The record grids have no footer summaries |
| `maxPageSize` | Follows from the sizes, see above |
| `realtime.*` | Needs Mercure, not installed; its topics would also need a workspace of their own |
| `restriction` | Says the list is cut by permissions: a fact to compute, not to choose |
| `grouping`, `pagination.options` | Need code of their own (child rows, a custom paginator) |

## Phase 0: gridview-bundle

- **Types**: a UI setting may be a yes/no, a number, a list of numbers or a text, besides a choice.
  The form picks the control from the type. A yes/no is a select of three
  (**inherits · Yes**, **Yes**, **No**), since a checkbox cannot say "inherit".
- **`UiSettingApplierInterface`**, optional: `apply(array $options, mixed $value): array`, for a
  setting that does not write one leaf (the layout's tokens). The others keep `optionPath()`.
- **Pagination**: the page sizes go through the settings too, under `pagination.*`.
- **The settings' scope** of a grid, apart from its id: `setUiSettingsScope(?string $scope)` on the builder.
  Several grids may share one; null opts a grid out. By default the id, as today.
- **Values over the settings**: pinned on the builder, applied after them. The app gives there what a view declares.
- The bundle ships the settings that only depend on it. Each one can be turned off by the
  application, so an upgrade does not add fields to a modal that did not ask for them.
- Its docs (`18_ui-settings.md`, `11_configuration.md`), its tests, a minor release. No break: a
  setting written today keeps working.

### As delivered

- **Pinned settings, not options**: `setPinnedUiSettings(['page_size' => 100])`. A view's values follow
  the rules of the stored ones, and phase 4 uses the same names. An unknown key is an error.
- `fedale_gridview.ui_settings` lists the settings offered, `[renderer]` by default. All those of the
  table are there but `renderers` and the texts (phase 3).
- `GridDescriptor` takes `hints`, a sentence under a field: for phase 1, which view pins an option.
- `UiSettingsFormBuilder`, the modal's form as a service, for the pages of phase 2.
- `filter_clear: chip` adds the chips' token to the layout, which the default one does not have.
- `use_turbo` off: the modal reloads the page after a save (tried in a browser with phase 1, both ways).
- The rows-per-page menu lists the size in use even when it is not one of the options.

setting-bundle needs no change if the lists and the texts per language are kept as strings, checked by
the setting's own `constraints()`. Confirmed for the lists.

## Phase 1: the object

- `RecordGridFactory` gives every grid of an object the scope `record_<object>`, and pins what the
  view declares (`page_size`, `board.default`).
- `board.default` must tell "not said" from "no": `GridBoardDto::$isDefault` becomes nullable.
  Bump the snapshot key's version (`CachedMetadataRegistry`).
- `RecordGridDescriptors` lists objects, no longer a scope per view. The modal opened on any view
  sets its object, and says so.
- When a view pins an option, the modal says which view does: otherwise a saved value seems lost.
- The activity log, the console's log and the preview of a view opt out (null scope).
- The settings from `page_size` to `show_page_size` in the table, except `renderers`, `responsive` and the texts.

**Behaviour that changes**: `views.md` says an administrator can choose the board in the grid's
settings. That choice now loses to a view with `default: true` or `false`. A value stored for a view
that is not the default (`grid:record_pet__board`) is no longer read: it stays visible, and can be deleted,
in `/console/settings/stored`. Look for such values on the test server before the release.

### As delivered

- `RecordGridFactory::settingsScope()` and `pinnedSettings()`. The modal offers the renderers of any view of
  the object: one without a board skips the value.
- A view's compiled board keeps `opensAs` (`board`, `table`, null) in place of `default`. No migration: a
  `false` compiled before is read as nothing said, until the view is saved again.
- The visual editor asks **Opens as**: the settings, a board, a table.
- With the title hidden the page keeps an `h1` for screen readers.
- The cap of 100 rows on a view asking for more was real, and is gone.
- Needs gridview-bundle 1.16.0.

## Phase 2: the workspace and the app

- `/admin/settings/grids`, **Grids** in the sidebar's Settings, behind `admin.settings` as its siblings.
- `/console/settings/grids`, for the system admins; a change goes to the system admins' log
  (`settings.system_changed`), with its old and new value.
- Both are the same form as the modal, grouped: **Rows and pages**, **Appearance**, **Filters**,
  **Toolbar**. Each field names what it inherits and from where: **App's · 50**, **Default · 25**.
- The workspace's page lists the objects with values of their own, each with a link: otherwise a
  change that "does nothing" on one object has no explanation.
- **One place per level**: the modal loses its "All grids" scope. Today `admin.metadata` is
  enough to change every grid of the workspace; from here on that takes `admin.settings`.
- `settings.md`: the levels, the pages, and its `gridview.ui page_size` example, which today names
  a setting that does not exist and becomes true with phase 1.

### As delivered

- No change to the bundle: the app no longer imports its window's route. `GridSettingsController` has the three
  pages, `GridSettingsForm` the form they share (built by the bundle's `UiSettingsFormBuilder`), and
  `/o/<object>/grid-settings` is the window's body, for one object.
- What a field inherits is worded as on the other settings' pages: **System's · 50** rather than **App's · 50**.
- `GridSettingDefaults` reads the code's values from the bundle's configuration, so that **Default · 25** is
  what the grid does.
- The default view (`renderer`) is on the object's form only: until phase 3 maps the cards and the list, a table is
  all the other levels could choose.

## Phase 3: cards, list, narrow screens, texts

- `renderers`: cards and list mapped on every record grid, tried in the browser with every field
  type, in both themes.
- `responsive`, with the priority by position, and `priority` on a view's column.
- `empty_text` and `caption`, a field per enabled language, the default language as fallback.

### As delivered

- No change to the bundle. The three settings it does not have are the app's (`Record/UI/Grid/Setting`), their labels in
  `translations/GridviewBundle.<locale>.yaml`, where the bundle looks for them.
- `RecordGridFactory` maps every renderer and `RecordGridRenderers` keeps those to offer: with no setting, the table and
  the board, so no grid changes with the upgrade. The renderer a grid opens with is always offered.
- `renderer` is on the three pages. `caption` is an object's only.
- The texts are one JSON value per level: the languages of two levels are never mixed.
- `priority` by position counts from 0: the first column never folds. The metadata snapshot is at v14.
- Seen, left to the bundle: in the filter bar above cards and list, fields of different heights are not aligned at the top.

## Phase 4: the options in a view

- `options:` in a grid view's YAML, with the same names and checks as the settings, and in the
  visual editor (**Grid** section):

  ```yaml
  columns: [title, stage]
  page_size: 100
  options: { pagination_mode: infinite, show_export: false }
  ```

- `page_size` and `board.default` stay where they are; naming them in `options` too is an error.
- `GridViewCompiler` belongs to Metadata, the settings to Record: it asks through a contract, as it
  does for the renderers (`GridRendererCatalogInterface`).
- A package whose view has `options` is refused by an older app (unknown key): the package must require
  the app's version. The settings of the other levels are not exported.

### As delivered

- The contract is `GridOptionCatalogInterface`, implemented by `GridOptions` (Record). A view's values are compiled to what
  a setting stores and pinned on the grid, so names, checks and labels have one source.
- In YAML a list is a list and the texts are a map, or one text for the default language.
- `renderer` is among the options: a view may open as cards or a list. Refused with a `default` on the board.
- An option the application no longer offers is skipped on a view saved before, not an error.
- The editor's preview stays a plain table of five records: the options do not show there.
- The metadata snapshot is at v15.

## Tests

- **Precedence**: one option set at every level, taken away one level at a time; the same for a
  `false`, a value easily mistaken for "not set".
- **Workspaces**: a workspace's value never reaches another one, in worker mode too (`WorkerModeTest`).
- **Every setting**: over HTTP, its effect in the page's HTML, not only the value stored.
- **Access**: each page and the modal, with and without its permission.
- **Views**: a pinned value wins; a view that says nothing inherits its object's.
- **Bad values**: a size of 0 or 501, a renderer no longer mapped: skipped, the next level applies.
- The activity log and the console's log unchanged by any value.

## Decided (2026-12-28)

1. The options left out ("Not offered, and why") stay out.
2. The modal's "All grids" goes away in phase 2, and the workspace's defaults take
   `admin.settings`: one place per level.
3. The phases in the order written.
