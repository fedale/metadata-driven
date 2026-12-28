# Plan: blocks

Status: **approved** on 2026-12-28, with the recommended choices. Phase 0 (the common sidebar) merged into
`main` on 2026-12-28; phase 1 merged on 2026-12-28, branch
`blocks_phase_1` (see "Phase 1 as delivered"); phase 2 merged on 2026-12-28, branch
`blocks_phase_2` (see "Phase 2 as delivered"); phase 3, the YAML, merged on 2026-12-28, branch
`blocks_phase_3`, and its visual editor, done on branch `blocks_visual_editor`, merged 2026-12-28 (see "Phase 3 as delivered"); phase 4, done on
branch `blocks_content`, merged 2026-12-28 (see "Phase 4 as delivered"); phase 5, the packages, done on branch
`blocks_packages`, merged 2026-12-28 (see "Phase 5 as delivered: the packages"), and the MCP tools done on branch
`blocks_mcp`, merged 2026-12-28 (see "Phase 5 as delivered: the MCP tools").

Asked on 2026-12-28, after the workspace's common sidebar (branch `common_sidebar`): what the
sidebar shows should be made of blocks, each saying what it shows and to whom, for the whole block
and for each of its items; the blocks placed in the sidebar, in the content or in the header,
perhaps with a token. The user decided the same day that **the admin manages them from the
interface**, not the developers alone. They made clear, before phase 2, that **a block isn't the
sidebar's**: the admin makes block-1, block-2, block-3…, then says, still in the admin, where in the
layout each goes (block-1 and block-4 in the sidebar, say).

## The idea

- A **block** is a named piece of a page: a menu, a text, a tile of a dashboard.
- A **region** is a place that takes blocks: the sidebar first, then the header and the content.
- A **layout** lists, for a region, its blocks in order.

Two kinds of block, one list for the admin:

| | Built in | The workspace's |
|---|---|---|
| Defined | In PHP, by the module it is about | In YAML, on `/admin/blocks` |
| Examples | `records`, `manage`, `account`, `object_pages` | `sales_menu`, `welcome` |
| The admin may | Place it, move it, leave it out | The same, and write, change and delete it |

A built-in block isn't copied into the database: a new version of the application changes it
everywhere.

## A block of the workspace

```yaml
type: menu
label: Sales
visible_to: [ROLE_SALES, admin.members]     # optional: every member when omitted
items:
  - { object: deal }
  - { view: deal.won }
  - { form: order }
  - { dashboard: sales, label: This year }
  - { page: members, visible_to: [admin.members] }
  - { url: 'https://example.com/help', label: Help }
```

The name is outside the source, as a dashboard's is.

| Type | Shows | Its keys |
|---|---|---|
| `menu` | Links | `items`, 1 to 50, one level |
| `text` | A text in Markdown, its raw HTML escaped (as the branding's public note) | `text` |
| `tile` | One tile of a dashboard, in a lazy frame | `dashboard`, `tile` |

- An item opens one of: `object`, `view`, `form`, `dashboard`, `page` (a page of the application) or
  `url` (`https` only). `label` is optional but for a `url`: the target's own label otherwise.
- `page` takes a name from a catalogue the modules declare, each page with its permission; never a
  route name. Route names stay free to change, and no item can lead to an action.
- No HTML and no Twig, in any type: whoever holds `admin.metadata` must not be able to run a script
  in another member's session.
- Labels and texts are translated on the Translations page, through `TranslatableTextsInterface`, as
  the dashboards' are; `{t:name}` works in them too.

## Permissions

- `visible_to` lists roles and permissions: holding **one** is enough (`AccessCheckerInterface::holds()`).
  It is on the block, on an item, or on both: an item shows to whoever passes both.
- **It only ever hides.** An item is also left out when its reader may not open what it leads to: an
  object they can't read, a form they can't fill in, a dashboard of other roles, a page whose permission
  they lack. The admin repeats none of this, and `visible_to` gives nobody access.
- The page behind a link keeps its own checks: hiding a link protects nothing, and the editor says so.
- A block with no item left to show isn't shown, nor is its title.
- A deleted role stays in the list, as in the dashboards: taken out, the last one would open the block to
  everyone. A renamed one is followed.

## Regions and layouts

```yaml
sidebar:
  default: [page, records, sales_menu, manage]
  admin: [page, manage, records]
```

- An **area** is a set of pages: `default`, `records`, `dashboards`, `admin`, `account`. An area without
  a layout of its own takes `default`'s.
- `page` stands for what the page itself adds (its `sidebar` block in Twig): an object's admin pages, the
  account's. It can be moved but not left out: these pages have no other links. First by default (see
  "Known at the start").
- What the application ships is the layout of a workspace that has none. A block left out is out;
  a built-in block a later version adds is offered in the editor, not placed by itself.
- A block is placed once in a region.

### The tokens

In the regions made of a list, no token is needed. Where there is a text to place a block in (a form's
layout, a text block in the content), it is `{block:name}`, like `{t:name}`: a prefix no field can have.
It isn't called a design token: in this project those are the CSS variables (`--md-*`, `--gv-*`).
Blocks inside blocks are refused when saved, so there are no cycles.

## Not to lock anyone out

- The header's brand, workspaces, notifications and account menu are fixed; only its links are a region.
- `/admin/blocks` answers whatever the layouts say, and **Return to the standard layout** is on it.
- `blocks:reset` does the same from the console.
- A layout or a block that can't be read (written by a later version, or by hand) is skipped and logged;
  a page never fails because of a block.

## In the code

- A module `Block`. `BlockContract` has the ports, implemented where the knowledge is:
  - `BlockProviderInterface`: a module's built-in blocks. `records` from Record, `manage` from Admin,
    `account` from User; each returns items (label, address, icon, count, whether current), not HTML.
  - `BlockTargetsInterface`: what an item may lead to, who may open it, its label. Implemented by Record
    (objects, views, forms) and Dashboard, and by each module for its `page`s.
- `Block` sees `MetadataContract`, `AccessContract`, `DashboardContract` (the tiles) and `Shared` only; the
  other modules see `BlockContract`. Deptrac holds it.
- One renderer, `block_region('sidebar')` in Twig, and one template per type. `templates/_sidebar.html.twig`
  and `admin/_sidebar.html.twig` become the `records` and `manage` providers.
- Tables, both under the workspace's row security, as `core.dashboard`: `core.block` (id, name, source) and
  `core.block_layout` (region, area, blocks), a block referenced by id so that a rename doesn't move it.
- `MetadataDependentInterface`, as `NamesInDashboards`: archiving an object, a view or a form that an item
  names is refused, a rename is followed. A deleted dashboard takes its items away.
- The menu is on every page, so its cost is too. What it reads is read once per request, in a service that
  implements `ResetInterface` (worker mode). Never cached across readers.

## Phases, a branch each

Each ends with its docs, its tests and `make qa`, and waits for the user's review.

### 0. The common sidebar

Merged into `main` on 2026-12-28, branch `common_sidebar`. Phase 1 starts from it.

### 1. Built-in blocks in the sidebar

The module, the providers, the renderer and the standard layouts, in PHP; no table, nothing for the admin
yet. The look stays the same, but for two defects seen on `common_sidebar`:

- on an object's admin pages, its own entries (Fields, Views…) are below Manage, out of view on a laptop:
  `page` goes first;
- on a phone, an object's Fields page scrolls sideways: to find out whether it did before, then to fix.

Done when: the existing sidebar tests pass on the new code; each entry of `manage` is tested with and
without its permission; a module adds a block without touching a template.

### 2. The layout, in every region

`core.block_layout`, `/admin/blocks` under Manage (`admin.metadata`): the blocks and where each is; the
layout, where any block goes in any region (header, sidebar, over and under the content, footer), for
every page or an area; the standard layout back; `blocks:reset`. The header and the content were in phase
4: moved here, since a block belongs to no region.

### 3. The admin's own blocks

`core.block`, the types `menu` and `text`, `visible_to`, the YAML editor with its errors, then the visual
one (items from a list, roles ticked) and a preview **as a role**. The translations, the renames, the
archiving refused. Listed and placed with the others, on the pages of phase 2.

Done when: for each kind of item, a reader without the right on its target doesn't see it, `visible_to` or
not; a text with a script in it shows it as text.

May be split in two branches: the YAML, then the visual editor.

### 4. Blocks inside the content

The type `tile`; `{block:name}` in the forms' layouts and in the text blocks.

### 5. Integration

Blocks in packages (format, export, install, upgrade, uninstall: a release of
`fedale/metadata-driven-package-format`), the MCP tools. A package brings blocks; it never changes the
workspace's layouts, but offers to place them.

## Choices (the recommended options, confirmed on 2026-12-28)

1. **Who writes blocks**: whoever holds `admin.metadata`, as for the dashboards. Otherwise a new
   `admin.blocks`, for someone who arranges the pages without touching the model.
2. **The Navigation page** (`/admin/navigation`, the sections of the home page): kept apart. It says how the
   home page is grouped; the blocks, what is around the pages. Otherwise the sections become `menu` blocks:
   one idea fewer, but a migration and a change of the package format.
3. **The top bar and Manage** say the same thing twice (Members, Workflows, Settings): left as it is until
   phase 4, where the admin may take the links out.
4. **Blocks of a single member** (their own menu): not planned. The personal dashboards show the way if asked.

## Known at the start

- The sidebar now reads the dashboards and counts the objects, forms and views on every page. To be measured
  in phase 1; counts could then load apart.
- On a phone the sidebar is above the content: many blocks push the page down. Phase 1 looks at folding it.
- The portals, the sign-in pages and the system console have no blocks.

## Phase 1 as delivered

- Module `Block`: `Regions` (the layout of each region, what each reader sees), `BlockProviderInterface`,
  and `MenuExtensionInterface`, not in the plan: the Dashboards entry is in the records' menu, and the
  Record module can't know of the dashboards. Guide: [../architecture.md](../architecture.md), "Blocks".
- Blocks `records` (Record, extended by Dashboard) and `manage` (Admin). **Not blocks**, unlike the plan's
  table: the account's menu and an object's admin pages. They stay what the page adds: the first is on the
  console too, which has no blocks, the second needs the object of its page.
- `BlockTargetsInterface` waits for phase 3, whose items need it.
- The two defects: `page` comes first. The sideways scroll on a phone was there before the sidebar: a
  visually hidden heading, positioned, left the content's box, now `position: relative`.
- On a phone the blocks are folded behind a **Menu** button, a checkbox, so without JavaScript.
- Cost: about 2 ms a page (medians of 24 requests in the test environment, a model of one object).

## Phase 2 as delivered

- Migration `Version20270107100000`. `Layouts` (what goes where), `Blocks` (those there are), `Regions` (what a
  reader sees), `BlockAdminController`; guide: [../admin.md](../admin.md), "Blocks".
- The links of the top bar are a block, `shortcuts`; a block shows as a column in the sidebar, as a row
  elsewhere (`block/bar.html.twig`).
- A layout holds the names of the blocks. The built-in ones have nothing else; phase 3 may put the ids of the
  workspace's own there, so that a rename doesn't move them.
- Moved with buttons, no dragging. The layouts are read once a request, all together.
- `workspace:reset` brings the standard layout back.

## Phase 3 as delivered: the YAML

The first of its two branches; the visual editor (items from a list, roles ticked) and the preview as a role are
the second. Migration `Version20270108100000`; guides: [../admin.md](../admin.md), "Your own blocks", and
[../architecture.md](../architecture.md), "Blocks".

- `folds`, not in the plan: folded under its label, as Manage is.
- An item opens a thing once in a menu: what it opens is the key of its label's translation, which so
  outlives another place or another wording.
- `BlockTargetsInterface` returns the links a reader may open (`links()`), many at a time: a menu of
  dashboards reads them once.
- **Only objects hold an archiving back.** A form, a view or a dashboard is deleted, not archived, and takes
  its items away, as in the navigation. None of them is renamed from the admin; a dashboard a package's
  upgrade renames loses its items.
- **No `{t:name}` in a block**: its texts are translated themselves.
- The name of a block is set once, as a dashboard's. The layouts hold its id all the same.

## Phase 3 as delivered: the visual editor

The second branch, `blocks_visual_editor`; no migration.

- `block_editor_controller.js` on `assets/block/model.js`: the items as a list, the panel of the one chosen, a text's
  Markdown. The list and the preview were the grid views' editor's: now both have them from `assets/editor/list_editor.js`.
- The preview as a role is for **one role** and those it contains, not for a member: someone with two roles may see
  more. `ActingRoleInterface` swaps the security token, so nothing about visibility is written twice.
- `preview` is a name no block may have any more, as `new` and `layout`: its address is the preview's.

## Phase 4 as delivered

Branch `blocks_content`; no migration.

- **The tile by its title**, not its number: a tile moves more often than it is renamed, and a number would then show
  another one without a word. A title changed in its place is followed, as its translations are; so is a dashboard's
  name, menus included (what phase 3 left out).
- `Block` doesn't see `DashboardContract`, unlike planned: `BlockTilesInterface` and `DashboardNamesInterface` are ports of
  its own, as the others.
- **Not in the header**: a tile isn't offered there, and a text placed there shows without its tiles.
- **A token is refused** where it would do harm or nothing: inside a tag, in a sentence, in a section of a form, twice in a
  layout, for a block that isn't there. A block a token places can't be deleted, as a `{t:name}` text.
- The built-in blocks may be placed too. The portals' forms leave the tokens out.
- The preview as a role shows whether the tile is seen, with the admin's figures: the frame is asked by the browser, as
  the admin. The page says so.
- For phase 5: a package with a form that places a block is refused where that block isn't.

## Phase 5 as delivered: the packages

Branch `blocks_packages`; no migration. Split in two, as phase 3: the packages, then the MCP tools. It needs **2.15.0 of the
format** (`fedale/metadata-driven-package-format`, the kind `Block`), released on 2026-12-28.

- **No layout in a package**, as planned. "Offers to place them" is a notice after an install or an upgrade, with a link
  to the Layout page: no region is proposed, since a package can't know what the workspace has where.
- **References by id**, page names and https addresses aside; `visible_to` has a form of its own for a right on an object or a
  field, whose permission's name changes with the object's.
- **Reserved, then written**: a form may place a block that opens that same form.
- **A block can't be renamed by an upgrade**: its name is set once in the application too.
- An export is refused when an exported form places a block that isn't exported: it was written whole before, and refused by
  whoever installed it.
- **Fixed on the way**: the blocks and the layouts read during a transaction stayed in memory after its rollback, so a trial
  followed by the install in the same process found the names taken.

## Phase 5 as delivered: the MCP tools

Branch `blocks_mcp`; no migration. In `Block/UI/Mcp`, for MCP clients and the assistant of the application alike:

- `list_blocks`, `get_block`, `preview_block`, `save_block`, `delete_block`, on the services of the admin's pages; all for
  `admin.metadata`, the last two for a connection that may change the model.
- `preview_block` takes a **role**, as the editor's preview; unlike it, it may be told which block it would replace, so that
  nesting is checked as on save.
- **No tool changes the layout**: `save_block` says where the block is and gives the address of the Layout page. To add only if
  asked, as `change_navigation` does for the home page.
- `describe_platform` has a `blocks` part (`PlatformGuide::BLOCKS`, held to the module's lists by a test), and `blocks/*.yaml` among
  the documents of a draft.
