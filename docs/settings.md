# Settings: system, workspace and account

The theme, the language and the formats (time zone, date, time, number, first day of the week)
can be chosen at three levels. Each level either chooses a value or inherits the one above it:

```
account (My account)  →  workspace (/admin/settings)  →  system (/console/settings)  →  automatic
```

- **Account**: a user's own choice, on [their account page](access.md#my-account--account) or in
  the account menu under their avatar. Accounts are global, so it is the same in every workspace.
- **Workspace**: the default for its members and for its pages before signing in (the sign-in
  page, the forgotten password). Changed on `/admin/settings` by whoever holds `admin.settings`.
- **System**: the default for every workspace that chooses nothing, and for the
  [console](workspaces.md#the-system-console). Changed on `/console/settings` by the system admins.
- **Automatic**: nobody chose. The theme follows the device's light or dark setting, the language
  is the best match of the browser's languages (see [Languages](i18n.md#languages-of-the-users)),
  the time zone is the browser's, and the formats follow the language.

Any level can also choose **automatic** explicitly. For example, a workspace can go back to the
device's theme even though the system forces a dark one, and an account can do the same even
though its workspace forces one.

On the console there is no workspace level: account → system → automatic. Before signing in there
is no account level. Instead, the browser's `md_theme` cookie (set by the light / dark toggle of
the sign-in page, or by an account's choice made in that browser) comes before the workspace's
theme.

## The settings

| Setting | Values | Automatic |
|---|---|---|
| Theme | Light, Dark | The device's light or dark setting |
| Language | One of the enabled languages (`en`, `it`, `fr`, `es`, `de`) | The browser's language, else English |
| Time zone | Any IANA time zone (`Europe/Rome`) | The browser's, else UTC (see below) |
| Date format | `medium` (12 Mar 2024), `dmy` (12/03/2024), `mdy` (03/12/2024), `dmy_dot` (12.03.2024), `iso` (2024-03-12) | The language's short date: 12/03/2024 in Italian, 3/12/2024 in English |
| Time format | `24h` (14:30), `12h` (2:30 PM) | The language's: 14:30 in Italian, 2:30 PM in English |
| Number format | `comma_dot` (1,234.56), `dot_comma` (1.234,56), `space_comma` (1 234,56), `apostrophe_dot` (1'234.56), `none_dot` (1234.56) | The language's |
| First day of the week | `monday`, `sunday`, `saturday` | The language's: Monday in Italian, Sunday in English |

### Where the formats apply

- **The record grids**: the dates, the times, the dates with a time and the numbers of the cells
  (and of the virtual columns that show them); the date filter's calendar, in the date format and
  starting on the first day of the week. A view's `date` renderer keeps the `format` the view
  gives it (see [Views](views.md)).
- **The record forms**: a date with a time is shown and typed in the time zone. The date inputs
  themselves are the browser's, drawn in its own language whatever the date format.
- **The pages**: the members, the invitations, the packages, the workflows and their runs, the
  imports, the notifications, the sessions and the second factor of the account page.
- **The emails** of a password reset (the account's formats) and of an invitation (the
  workspace's or the system's: the invited may have no account yet): the expiry, with its time
  zone named.

The CSV export follows the grid as it is shown, as before. The CSV import, the workflows, the
webhooks and the packages keep reading and writing ISO dates in UTC.

### Time zones

A date with a time is a moment, stored in UTC (`TIMESTAMPTZ`). It is shown in the time zone, and
one typed in a form is read in it: 10:00 typed in Rome is stored as 09:00 UTC in winter. A day (a
date without a time) and a time of day have no time zone: they are shown as they are.

Automatic means the browser's time zone. The pages tell it to the server in the `md_tz` cookie, so
the first page a new browser opens is still in UTC. Where there is no browser (an email), automatic
is UTC. On the account page, when the time zone in use is not the device's, **This device is in
Europe/Rome. Use it** chooses the device's.

The grid's date filter picks days in the time zone too: "from the 13th to the 13th" is the 13th in
Rome, from 00:00 to 23:59:59 there.

## The pages

Each select starts with the choice that inherits, and names what it would give. Each format shows
an example of what it writes: **Workspace's · 12/03/2024**, **From the language · 3/12/2024**,
**1.234,56**; each time zone its offset and name, **(GMT+01:00) Central European Time (Rome)**, in
the order of the offsets.

- On **My account**, **Preferences** (`/account/preferences`): the theme is a row of cards (each one drawn in its
  theme): **Workspace's · Dark** (or **System's · …**, or **Default · Device's** when nobody above
  chose), **Device's**, **Light**, **Dark**. The language is a select with the same kind of first
  choice. Then **Formats**, a select per format. They save themselves as they change; the page
  comes back in the language and the formats chosen.
- On **`/admin/settings`** (**General**, the first of the workspace's settings pages): **Appearance**
  (the workspace's theme and language) and **Formats**, the first choice being **System's · …** (or
  **Default · …**), then the automatic one, then the values; one **Save**. The page is linked as
  **Settings** in the top bar and in the admin's sidebar, for whoever holds `admin.settings`; in
  the sidebar, Settings opens to **General**, **Branding**, **Layout** and [**Grids**](#the-grids), a page each.
- On **`/console/settings`**: the same for the system. Its first choice is the automatic one, since
  there is nothing above it to inherit.

The account menu under the avatar keeps **Light / Dark / Device** and marks the theme in use,
whether chosen or inherited.

## From the console

```bash
symfony console preferences:show                          # the default workspace's, the system's, what a member gets
symfony console preferences:show --workspace=acme
symfony console preferences:set theme dark --workspace=acme
symfony console preferences:set locale it --system        # every workspace that chooses none, and the console
symfony console preferences:set timezone Europe/Rome --system
symfony console preferences:set date_format iso --workspace=acme
symfony console preferences:set theme inherit --workspace=acme   # back to the system's
```

See [Console commands](console.md#preferencesshow-preferencesset).

## Branding

A workspace (only a workspace: the console and the system have none, and nothing is inherited)
can have its own look, on `/admin/settings/branding` (**Branding**, under Settings in the admin's
sidebar), for whoever holds `admin.settings`:

| Setting | What | Where it shows |
|---|---|---|
| **Style** | **Standard** (green, the system's font), **Corporate** (blue, a neo-grotesque sans, square corners), **Editorial** (burgundy on warm paper, serif headings), **Soft** (violet, a rounded sans, round corners), **Studio** (teal, a geometric sans; the navigation in a column on the left), **Ledger** (amber, monospaced headings; denser pages, an amber header, the sidebar on the right) | The palette and the typeface of every page of the workspace, the sign-in page too, in both themes; for Studio and Ledger the layout too |
| **Project color** | A colour, or none ("No color") | The accent of the workspace's pages (buttons, links, focus, the active page of the grids…), in both themes; the logo's tile; the sign-in page's background when it has no picture; the emails' buttons and the band on top of them |
| **Project logo** | White, 40×40: SVG or PNG, 1 MB at most | The top bar (with the workspace's name, in place of "Telaium"), the sign-in card, the [portals'](portal.md) pages |
| **Public foreground** | JPEG, PNG or WebP, 5 MB at most | The sign-in page, beside the form; the portals' sign-in and sign-up |
| **Public background** | JPEG, PNG or WebP, 5 MB at most | The sign-in page and the portals' pages, behind everything |
| **Public favicon** | 32×32: ICO, PNG or SVG, 100 KB at most | The icon of the browser's tab, on every page of the workspace |
| **Public note** | Markdown, 500 characters at most | The sign-in page, under the form; the portals' sign-in and sign-up |

- The [portals](portal.md) wear the workspace's branding, as its sign-in does: one look for the
  back office and every portal of the workspace. The emails take its colour (the buttons, the band
  on top); the application's blue where there's none, and on the console's emails.
- A style is a palette and a typeface, each with a light and a dark version: the theme (light,
  dark or the device's) still picks which one. **Standard** is the application's own, what a
  workspace that chooses nothing gets; choosing it again keeps nothing. The project color, when
  there is one, replaces the style's accent and keeps its neutrals and its typeface.
- **Studio** and **Ledger** rearrange the page as well. Studio turns the top bar into a column on
  the left, as tall as the window, with the links one under the other and the account's menu at
  its foot; the **Header height** of the layout does not apply to it. Ledger makes the text and
  the spacing smaller, draws the header in amber and puts the sidebar (on the pages that have
  one) on the right of the content. On a narrow screen (below 768 px) both stack the page as the
  standard style does. Only the look changes: the links and the content keep their order.
- The typefaces are the fonts installed on the device: each style lists a few families and the
  page uses the first one installed, so nothing is downloaded and the same style can look slightly
  different from one device to another.
- A developer adds a style to the list in CSS, with no template to change: see
  [Architecture](architecture.md#styles).
- The colour is a single value: the page derives the accent's shades from it for the light and the
  dark theme, and writes the text on it (a button, the logo's tile) in white or black, whichever
  contrasts more.
- Each file has **Remove** next to its current one. One **Save branding** saves the whole section; a
  file refused (another type, too big) is said on its input, and the rest is saved.
- **See the sign-in page** opens the workspace's sign-in page as its visitors see it, its form
  disabled (`/admin/settings/sign-in`): the sign-in page itself sends a signed-in user home.
- The pictures are turned upright, made narrower when they are wider than they need (1200 pixels
  for the foreground, 1920 for the background) and kept as WebP. The logo and the favicon are kept
  as they are; an SVG is sanitized first (no scripts, no event handlers, no references outside it).
- The note is Markdown (**bold**, _italics_, links, lists); its raw HTML is shown as text, and links
  to `javascript:` and the like are left out.

The files are served to anyone (the sign-in page shows them) at `/branding/<kind>/<hash>.<ext>`,
on the workspace's host only, the current ones only, cached for a year (their name changes with
their content). An SVG is served with a policy that loads and runs nothing
(`Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox`).

From the console, for the command's workspace:

```bash
symfony console branding:set style editorial --workspace=acme
symfony console branding:set color '#6644ff' --workspace=acme
symfony console branding:set logo path/to/logo.svg --workspace=acme
symfony console branding:set note 'Questions? Write to **help@acme.example**.' --workspace=acme
symfony console branding:clear background --workspace=acme
```

## Layout

A workspace (only a workspace, like its branding) chooses how its pages are laid out, on
`/admin/settings/layout` (**Layout**, under Settings in the admin's sidebar), for whoever holds
`admin.settings`:

| Setting | Choices | What |
|---|---|---|
| **Maximum width** | **Narrow** (1024 px), **Standard** (1280 px), **Wide** (1600 px), **Full** (the whole window) | How wide the pages grow: they follow the window up to it, and content wider than it (a grid with many columns) scrolls sideways |
| **Header height** | **Compact** (56 px), **Standard** (64 px), **Tall** (80 px) | The height of the top bar, at least: on a narrow screen its links wrap |
| **Search box from** | A number, 0 to 1000; empty, **20** | A Records page (Objects, Forms) lists more than this many: it shows a search box under its title, filtering the tiles as one types (see [the home page](getting-started.md#the-home-page)); 0, always |

**Standard** (and 20 for the search box) is the application's own, what a workspace that chooses
nothing gets; choosing it again keeps nothing. One **Save layout** saves the section. The values are the layout's design
tokens, `--md-layout-max-width` and `--md-header-height`, set on the workspace's pages (see
[Architecture](architecture.md#page-layout)); they are kept with the branding (`app.branding`,
keys `layout_width`, `header_height` and `search_threshold`, an int). Whether a page has a sidebar is not a setting: every
page of the workspace has it.

From the console, one setting at a time; `branding:clear` goes back to the standard one:

```bash
symfony console branding:set layout_width wide --workspace=acme
symfony console branding:set header_height compact --workspace=acme
symfony console branding:set search_threshold 10 --workspace=acme
symfony console branding:clear layout_width --workspace=acme
```

## The grids

How the record grids look and behave is set at three levels, the specific one winning over the general
one, option by option:

| Level | Set | Applies to |
|---|---|---|
| **Object** | **Settings** above a grid of the object, or **Grids** (`/admin/objects/<object>/grids`) among its admin pages | every grid view of the object |
| **Workspace** | **Grids** (`/admin/settings/grids`), under Settings in the admin's sidebar | every object of the workspace |
| **System** | **Grids** on the console's settings (`/console/settings/grids`) | every workspace |

A **view** that gives a value of its own (`page_size`, the `default` of its
[board](views.md#the-board), any other in its [`options`](views.md#options-of-the-grid)) wins over all of them. The object's settings name such views under the field, since a
value saved there does nothing on them. What a user picks on the grid (the rows per page, the board
or the table) comes before everything.

| Setting | Key | Values |
|---|---|---|
| Rows per page | `page_size` | 1 to 500; 25 when no level says |
| Page sizes to choose from | `page_sizes` | up to 10 numbers: `10, 25, 50` |
| Pagination | `pagination_mode` | `numeric`, `infinite` (on the table only) |
| Jump to a page from a list, from how many pages | `page_select`, `page_select_from` | yes or no; 2 to 1000 |
| Default view | `renderer` | `table`, `card`, `list`, or `board` where a view has one |
| Views to switch between | `renderers` | any of `table`, `card`, `list`, `board`: `table,card` |
| Show the column headers | `show_thead` | yes or no |
| Fold the columns on narrow screens | `responsive` | yes or no |
| Drag columns to reorder them | `reorder_columns` | yes or no |
| Text when nothing is found | `empty_text` | a text per language, up to 200 characters |
| Caption of the table | `caption` | the same; an object's only |
| Filters in the column headers | `filters_in_header` | yes or no |
| Filter bar | `filter_auto_bar` | `auto`, `on`, `off` |
| Clear button inside each filter | `filter_inline_clear` | yes or no |
| How to remove a filter | `filter_clear` | `header`, `input`, `chip`, `none` |
| Search inside a filter from how many choices | `filter_choices_from` | 0 to 1000 |
| Show the title, the search box, the saved searches, the columns menu, the export menu, the number of results, the rows per page menu | `show_title`, `show_search`, `show_saved_searches`, `show_columns_menu`, `show_export`, `show_summary`, `show_page_size` | yes or no |
| Update the grid without reloading the page | `use_turbo` | yes or no |
| Longest filter, in characters | `max_query_length` | 1000 to 8000 |

- The settings are in four groups: **Rows and pages**, **Appearance**, **Filters**, **Toolbar**.
- An empty field inherits, and names what it gets and from where: **Workspace's · 50**, **System's · 50**,
  **Default · 25**.
- The workspace's page lists the objects with settings of their own, and which: a change made there does
  nothing on them.
- "No" is an answer, not an empty field: an object set to "no" stays so when the workspace says "yes".
- Hiding a control is not a permission: a grid without its export menu still answers at the
  export's address.
- An object's take `admin.metadata`; the workspace's `admin.settings`; the system's are for the system
  admins, and a change is written in their log with the old and the new value.
- **Views to switch between** are the buttons above the grid, shown when there are two or more. The default view is
  always one of them, ticked or not. With no level saying anything they are the table and the board, so an object
  without a board has no buttons. **Board** does nothing on a view without one.
- **Cards** are headed by the first visible column. Cards and the list have no column headers: their filters are
  in a bar above them, and **Show the column headers**, **Fold the columns** and the caption act on the table only.
- **Fold the columns**: those that do not fit go under the row, behind a **+**. The last ones fold first and the
  first never; a view decides otherwise with the [`priority`](views.md#columns) of a column.
- **The texts** are kept together, all the languages of a level at once: a language left empty shows the
  text of the default one, not that of the level above.
- They do not touch the grids that are not of records: the history, the console's log.

## Every stored setting

The system admins see and change every value `fedale/setting-bundle` keeps, of the system and of
every workspace, on the console: **Settings** → **Every stored setting**
(`/console/settings/stored`). The pages above change most of them; this one changes any of them,
so a wrong value can break a page.

- **Free keys** (`core.setting`): a key, a type (`string`, `int`, `float`, `bool`, `json`), a value
  read as its type (`10`, `true`, `{"users": 10}`), and whether it is active: an inactive one is
  kept but not read, so the system's value applies, else the code's. **New setting**, **Change**
  (its value, its type and whether it is active; not its key or where it is), **Activate** /
  **Deactivate**, **Delete**.
- **Scoped** (`core.setting_scoped`): the declared settings of the application (`app.preferences`)
  and of the bundles (gridview's `gridview.ui`), each at a scope (`global`, or a level and an id:
  `grid:users`). A new one picks a declared setting and a scope; its value is checked against the
  setting (its type, its choices, its rules, the scopes it may be set at). **Change** changes the
  value only. A value whose setting is no longer declared is marked **not declared**, and can only
  be deleted. The branding's values (`app.branding`, the layout's too) are changed on the
  workspace's settings page only, with their files.

Both lists filter by where (the system, or a workspace by its name and number) and, for the scoped
ones, by namespace. Every change goes through the bundle, so its cache follows at once.

From the command line, the same:

```bash
symfony console setting:list                       # the free keys, every tenant
symfony console setting:list --scoped --namespace=app.preferences
symfony console setting:set limits.users 25 --type=int --tenant=0
symfony console setting:delete limits.users --tenant=0
symfony console setting:scoped:set gridview.ui page_size 50 --workspace=acme                              # every grid of a workspace
symfony console setting:scoped:set gridview.ui page_size 50 --scope=grid:record_contact --workspace=acme  # those of an object
symfony console setting:scoped:delete app.preferences theme --workspace=acme
```

## Where the values are kept

- The account's are in its profile, in `core.app_user_profile`: `theme` (`light`, `dark`, `auto`),
  `locale` (an enabled locale, or `auto`), `timezone`, `date_format`, `time_format`,
  `number_format` and `week_start` (a value of the table above, or `auto`). Null means the account
  inherits. Accounts that had chosen nothing before these settings existed simply inherit: as long
  as no workspace and no system value is set, they get what they got before (the device's theme,
  the browser's language).
- The workspace's and the system's are scoped settings of `fedale/setting-bundle` in
  `core.setting_scoped`: namespace `app.preferences`, scope `global`, with the workspace's number
  as `tenant_id` (0 for the system's). A value that is no longer offered (a language removed from
  `enabled_locales`) is ignored, so the level inherits again.
- The branding is scoped settings too, namespace `app.branding`, at the workspace's tenant only:
  `color`, `note`, and for each file the name it is stored under. The files are in the
  `workspace_branding` storage (`BRANDING_DIR`, `var/storage/branding` by default),
  `<workspace id>/<kind>-<hash>.<ext>`: back it up with the others. A deleted workspace's settings
  and branding files go with it.

An account that inherits its language, or wants its browser's, gets its emails in the language of
whoever sends them (the default language for a notification), as before these settings.

## Not yet

The emails have the project's color, not its logo: they hold no image. No setting keeps who changed it (the system admins' log is a
separate item).
