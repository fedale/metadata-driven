# Plan: system, workspace and account settings

Status: **approved** on 2026-12-01 with the recommended option of every decision (the first one
of each, "Decisions" below). Phase 0 (theme and language at three levels) done on branch
`settings_appearance`, merged into `main` on 2026-12-01; no migration. Built as planned,
with three differences: the dependency goes the other way (User sees Preference's Contract:
Preference keeps the workspace's and the system's values and the chain, User passes the account's
choice to it, through `AccountChoices` for the UI layer), so `preferences:show` has no `--account`
option (it would need the User module); the account menu's **System** button is now **Device**
(`auto`), since "system" is a level now; the workspace's page is linked as **Settings** in the top
bar. The settings' cache is off in the tests (`when@test`: the tests roll back the database).

Phase 1 (formats) done on branch `settings_formats`, merged into `main` on 2026-12-01;
migration `Version20261201110505` (five columns on `core.app_user_profile`). gridview's date
filter takes `firstDayOfWeek` in its client options: gridview-bundle 1.12.0, released on
2026-12-01 and required by the app. Built as planned, with these differences: the
cells of the grids go through gridview's `formatter` (no `timezone` option needed in gridview);
the Preference module reads the account's choices through a port of its own Contract,
`AccountPreferencesInterface`, implemented by User (`SignedInAccountPreferences`); the formats are
stored as codes (`dmy`, `dot_comma`…), labelled by examples; the CSV export follows the grid as
shown, as it already did (the plan said ISO); the invitation's email uses the workspace's or the
system's formats (the invited may have no account), the password reset's the account's; an
account's `auto` language is sent to the emails as none (the sender's choice), as before phase 0;
in English, the automatic time format is the 12-hour one (the grids used to write 24 hours).

Phase 2 (branding) done on branch `settings_branding`, merged into `main` on 2026-12-01;
no migration. `enshrined/svg-sanitize` and `league/commonmark` required. Built as planned, with
these differences: the note goes through `league/commonmark` directly (`PublicNote`: raw HTML
escaped, unsafe links refused), not `twig/markdown-extra`; the colour's tokens are derived in CSS
(`color-mix()` from `--md-brand`, on `<html data-md-brand>`), only the text on it in PHP
(`Branding::textColor()`); the colour input is gridview's `NullableColorType`; the sign-in page's
preview is a page of its own, `/admin/settings/sign-in`, its form disabled (the sign-in page sends
a signed-in user home); deleting a workspace now deletes its settings (`core.setting*` rows of its
number, the preferences' too) and its branding files.

Phase 3 (every stored setting) done on branch `settings_crud`, merged into `main` on 2026-12-01;
no migration: the plan is complete. fedale/setting-bundle's administration API, released as 1.2.0
(`SettingsAdminInterface`, implemented by `SettingsManager`; `ScopedSettingsAdmin`; the optional
`ManageableSettingStorageInterface` and `ListableScopedStoreInterface`, implemented by the Doctrine
storages and the cache; `StoredSetting`, `StoredScopedSetting`), required by the app. Built as planned, with these differences: the page is at `/console/settings/stored`,
linked from `/console/settings`; its lists are plain tables with a filter form, as the console's
other pages, not gridview grids; new interfaces rather than methods added to the bundle's existing
ones (a storage of someone else's keeps working); the commands take `--tenant=<id>` (the
command's workspace by default), the free key's type `--type`.

Asked by the user on 2026-12-01, with three screenshots as references (not as mock-ups to copy):

1. **Branding**, for a workspace only: a project colour, a logo, the sign-in page's foreground and
   background pictures, a favicon, a short public note.
2. **Formats**: time zone, date format, time format, number format, first day of the week.
3. **Theme and language** chosen for the system and for a workspace too, not only for an account.
4. A **CRUD of fedale/setting-bundle's settings**: list, create, change and delete the stored values.

Formats, theme and language can be set at three levels: the **system** (the console), a
**workspace** (its admin) and an **account** (`/account`). Each level either chooses a value or
inherits the one above.

## What is there already

- **The account's preferences**, on `core.app_user_profile`: `locale` (null: the browser's
  language), `theme` (`light`, `dark`, null: the device's), `notify_by_email`. `SecurityUser`
  carries locale and theme, reloaded on every request. `UserLocale` switches the request to the
  profile's language after the firewall; `base.html.twig` sets `data-gv-theme` from the profile,
  else from the `md_theme` cookie (before signing in). The account menu and `/account` →
  **Preferences** change them.
- **No system or workspace settings** in any page. The global choices are environment variables
  (`SECURITY_SINGLE_SESSION`, `SESSION_DSN`…) or `app.*` parameters.
- **fedale/setting-bundle 1.1** (`../setting-bundle`, the user's own), tables `core.setting`
  (free keys, per tenant, with the fallback tenant N → tenant 0) and `core.setting_scoped`
  (declared, typed settings resolved along a chain of scopes, tenant N's chain before tenant 0's).
  The tenant is the workspace's `number` (`SettingsWorkspaceProvider`), 0 for the console and the
  platform's defaults. Used today only by gridview's UI settings modal (namespace `gridview.ui`,
  levels `global` and `grid:<id>`). The bundle has no API to **list** or **delete** rows: the
  CRUD needs one (phase 3).
- **The workspace is known before signing in**: `HostWorkspaceListener` picks it from the host
  (`<slug>.<base host>`), so the sign-in page can show a workspace's branding.
- **Dates and numbers**: gridview's `DateType` / `DatetimeType` / `NumberType` format with
  `IntlDateFormatter` / `NumberFormatter` in the request's language, and take an explicit
  `pattern` (PHP `date()` format), `decimalSep` / `thousandsSep`, `locale`. Elsewhere the
  templates write `|date('Y-m-d H:i')` (members, packages, workflows, imports, sessions…) or
  `format_datetime` (notifications, emails in UTC). A view's `date` renderer has its own `format`.
  Date-and-time fields are `TIMESTAMPTZ`; the record forms use Symfony's `DateType` /
  `DateTimeType` as native `<input type="date|datetime-local">`, without a view time zone; the
  grid's date filter is gridview's flatpickr.
- **Files**: Flysystem storages `record_files` and `account_photos` (Imagine resizes the photos to
  WebP). No favicon in `public/`; the top bar's brand is the text "Metadata-driven".
- **The accent colour** is three tokens, `--gv-accent-bg`, `--gv-accent-border`,
  `--gv-accent-color`, each a `light-dark()` pair in `assets/styles/app.css`.

## How a value is resolved

One chain for every setting of formats, theme and language, most specific first:

```
account (core.app_user_profile) → workspace (setting_scoped, tenant N) → system (setting_scoped, tenant 0) → automatic
```

- **Account**: a column of the profile, null meaning "inherit" (decision 1). The account is
  global, so its choice is the same in every workspace; what it inherits depends on the
  workspace it is in.
- **Workspace and system**: fedale/setting-bundle's scoped settings, namespace
  `app.preferences`, level `global`, at tenant N (the workspace) and tenant 0 (the system). The
  bundle's resolver already walks (N, global) → (0, global), which is exactly this chain.
- **Automatic**, the last step, never stored: the browser's language (`Accept-Language`, else
  `en`), the device's theme, the browser's time zone (decision 4), and for the formats the
  conventions of the language (today's behaviour: 12/03/2024 in Italian, 3/12/2024 in English).
- **The console** has no workspace: account → system → automatic.
- **Before signing in** (sign-in page, forgotten password, invitation): workspace → system →
  automatic, with the `md_theme` cookie still first for the theme (the toggle of the top bar).

Every select shows what "inherit" would give, as the second screenshot does:
**Workspace's · 12/03/2024**, **System's · Dark**, **Automatic · Europe/Rome**.

A new module, **Preference** (`src/Module/Preference`), holds it: the setting definitions (one
class per setting, `AbstractSettingDefinition`), `PreferencesInterface` and
`PreferenceChoicesInterface` in its Contract, the pages of the workspace and the console. The
User module keeps the account's columns and the account page; it resolves the account's choice
and reads the inherited values through the Contract. Deptrac: User sees Preference's Contract.

## Phase 0: theme and language at three levels

- **Definitions** in `app.preferences`: `theme` (enum `light`, `dark`, `auto`) and `locale` (enum
  of the enabled locales, plus `auto`). `auto` is a value a level can store: the system can say
  "the browser's language" explicitly, and a workspace can override a system's `it` with it.
- **The account**: nothing to migrate. `theme` and `locale` null now mean "inherit" instead of
  "the device's / the browser's"; the same for everybody until a workspace or the system chooses
  something. `theme` takes `auto` too (an account that wants the device's whatever its workspace
  says), and so does `locale`.
- **Resolution**: `UserLocale` becomes the chain above (and runs on pages before signing in too,
  for the workspace's language); `base.html.twig` reads the resolved theme from
  `CurrentPreferences` instead of `app.user.theme`.
- **Pages**:
  - `/account` → **Preferences**: **Theme** as three or four cards (Light, Dark, Device, and
    **Inherit** with the inherited one drawn in it, as the third screenshot does, without its
    custom themes), **Language** as a select (today it is only in the account menu). They keep
    saving themselves (`autosave`). The account menu's choices stay, plus "Inherit".
  - `/admin/settings` (new, permission `admin.settings`, decision 9), section **Appearance**:
    theme and language of the workspace, each with **Inherit (System's · …)**.
  - `/console/settings` (new, system admins), section **Appearance**: the system's theme and
    language, the defaults of every workspace and of the console.
- **Commands**: `preferences:show [--workspace=]` (the stored values and what a member gets),
  `preferences:set <key> <value> [--workspace=] [--system]` (`inherit` clears it).
- **Tests**: the chain on each level (an account that inherits a workspace's dark theme, a
  workspace that overrides the system's language, the console skipping the workspace, the
  sign-in page in the workspace's language), the pages (save, inherit, the permission).
- **Docs**: new `docs/settings.md` (the three levels, the chain); access.md ("My account"),
  admin.md (the settings page), workspaces.md (the console's page), console.md (the commands),
  architecture.md ("Light and dark theme"), i18n.md (how the language is chosen), README index.

## Phase 1: formats

- **Definitions** in `app.preferences` and **columns** on the profile (null: inherit), each with
  `auto` (the language's conventions) as the last step:

  | Setting | Choices |
  |---|---|
  | `timezone` | an IANA zone (`DateTimeZone::listIdentifiers()`), shown "(GMT+01:00) Rome", grouped by region; `auto` |
  | `date_format` | `auto` · `medium` (12 mar 2024, the language's words) · `d/m/Y` · `m/d/Y` · `d.m.Y` · `Y-m-d` |
  | `time_format` | `auto` · `24h` (14:30) · `12h` (2:30 PM) |
  | `number_format` | `auto` · `1,234.56` · `1.234,56` · `1 234,56` · `1'234.56` · `1234.56` |
  | `week_start` | `auto` (the language's, `IntlCalendar::getFirstDayOfWeek()`) · Monday · Sunday · Saturday |

  A closed list, no free pattern (decision 5). Migration: five nullable columns on
  `core.app_user_profile`.
- **One formatter**: `Formats` in the Preference Contract (`date()`, `time()`, `dateTime()`,
  `number()`, `weekStart()`, `timezone()`), and Twig filters `md_date`, `md_time`,
  `md_datetime`, `md_number`. Every `|date('Y-m-d H:i')` and `format_datetime` of the pages goes
  through them; a date and time is shown in the resolved time zone.
- **Where they apply**:
  - the grid: `RecordGridFactory` passes `pattern` and the separators to gridview's columns, and
    the values of date-and-time columns already in the user's time zone; the date filter's
    calendar starts on `week_start` and reads its dates in that zone. Probably **gridview 1.12**:
    a `timezone` option on the date columns and the filter, and flatpickr's `firstDayOfWeek`;
  - the record's page, the notifications, the admin and console tables, the account page;
  - the emails: the recipient's own preferences (today they are in UTC);
  - a view's `date` renderer with an explicit `format` keeps its format (it is the view's choice),
    in the user's time zone.
- **Not**: the CSV import and export, the workflows' values, webhooks and the package format stay
  ISO and UTC (machines read them); the import keeps accepting what it accepts.
- **Forms** (decision 6): the inputs stay native, so the browser draws them in its own language's
  format; what changes is the time zone: a date-and-time typed in a form is the user's local time
  (`view_timezone` of Symfony's `DateTimeType`), stored as `TIMESTAMPTZ`. Today it is read in the
  server's zone: a fix in itself.
- **The browser's time zone** (decision 4): a few lines of JavaScript write it to an `md_tz`
  cookie (`Intl.DateTimeFormat().resolvedOptions().timeZone`); the first request of a new browser
  has none and uses UTC. The account page offers **Use this device's time zone** when the two
  differ.
- **Pages**: a **Formats** section on `/account`, `/admin/settings` and `/console/settings`, each
  select showing an example ("System's · 12/03/2024").
- **Tests**: the formatter for each choice and language, the chain, a date and time typed in Rome
  and stored in UTC, the grid's cells and filter, an email in the recipient's formats.
- **Docs**: settings.md (formats), views.md (the renderer's format and the time zone), i18n.md,
  access.md, admin.md, field-types.md (dates and time zones), database-tables.md.

## Phase 2: branding (workspace only)

- **Settings** in a namespace of their own, `app.branding`, level `global`, written only at a
  workspace's tenant (the app refuses tenant 0: the console stays unbranded, decision 8):

  | Setting | What | Where it shows |
  |---|---|---|
  | `color` | a hex colour | the accent of the workspace's pages; the logo's tile; the sign-in page's background when it has no picture |
  | `logo` | SVG or PNG, drawn white on the colour, shown 40×40 | the top bar (with the workspace's name), the sign-in card |
  | `foreground` | JPEG, PNG or WebP | the sign-in page, beside the form |
  | `background` | JPEG, PNG or WebP | the sign-in page, behind everything (cover) |
  | `favicon` | ICO, PNG or SVG, 32×32 | `<link rel="icon">` of every page of the workspace |
  | `note` | Markdown, 500 characters at most | the sign-in page, under the form |

- **The colour**: one hex value; `base.html.twig` writes `--md-brand` in a `<style>` of the page,
  and `app.css` derives the three `--gv-accent-*` tokens from it in both themes
  (`color-mix(in oklch, …)`), so the contrast of the theme is kept. The text on the colour (the
  logo's tile, a primary button) is white or black, whichever contrasts more (computed in PHP
  from the colour's luminance). Without a colour, today's green.
- **Files**: a Flysystem storage of their own, `workspace_branding` (`BRANDING_DIR`,
  `var/storage/branding`), `<workspace id>/<kind>-<hash>.<ext>`; the setting holds
  `<hash>.<ext>`. Pictures resized by Imagine (the background to 1920 pixels wide at most, the
  foreground to 1200, as WebP); the logo and the favicon kept as they are once checked (size,
  dimensions, type). A replaced or removed file is deleted from the storage. 5 MB at most (1 MB
  for the logo, 100 KB for the favicon).
- **Served to everyone**: `GET /branding/{kind}/{hash}.{ext}` on the workspace's host, public
  (the sign-in page needs them), cached for a year (the hash changes with the file). SVG
  (decision 7): sanitized on upload (`enshrined/svg-sanitize`: no scripts, no event handlers, no
  external references), and served with `Content-Security-Policy: default-src 'none';
  style-src 'unsafe-inline'; sandbox` and `X-Content-Type-Options: nosniff`.
- **The note**: `twig/markdown-extra` with `league/commonmark` (`composer require`), raw HTML
  escaped and unsafe links refused.
- **The top bar**: the logo and the workspace's name in place of "Metadata-driven" when the
  workspace has a logo; the text as today otherwise (decision 8).
- **Page**: `/admin/settings` → **Branding**, laid out as the first screenshot (two columns, a
  picker per file with **Remove**, the colour with its swatch and a clear button), saved by one
  **Save branding**; a preview of the sign-in page in a link.
- **Commands**: `branding:set <workspace> <kind> <file|value>`, `branding:clear <workspace>
  <kind>`.
- **Tests**: each upload (right, too big, wrong kind, an SVG with a script cleaned), the public
  route (another workspace's file not found on this host, the headers), the sign-in page with
  and without branding, the colour's tokens and text colour.
- **Docs**: settings.md (branding), admin.md, security notes in architecture.md (public files,
  SVG), database-tables.md if any table changes (none planned).

## Phase 3: a CRUD of fedale/setting-bundle's settings

- **The bundle, 1.2.0** (in `../setting-bundle`, `composer link` while working, released before
  the app requires it), so that the page goes through the bundle and its cache is invalidated:
  - `SettingsManagerInterface::delete(string $key, ?int $tenantId)` and a listing
    (`SettingStorageInterface::list(?int $tenantId)`: key, type, value, active, updated);
  - `ScopedStoreInterface::list(…)` (by tenant, namespace, level) and `delete(…)` of one row,
    through the caching store;
  - its README and tests.
- **The page**: `/console/settings/advanced` (system admins, decision 10), two tabs, each a
  gridview grid with filters:
  - **Free keys** (`core.setting`): tenant (**System** or the workspace's name), key, type,
    value, active, updated; **New**, **Edit** (the value checked against its type, `json` parsed;
    the bundle's validation when it is on), **Activate / Deactivate**, **Delete** (with a
    confirmation);
  - **Scoped** (`core.setting_scoped`): tenant, namespace, level, scope id, key, value; **New**
    picks a declared setting (namespace and key from `SettingDefinitionRegistry`) and a scope it
    supports, **Edit** goes through `ScopedSettingsWriter` (type, choices, constraints),
    **Delete**. A row whose definition is gone (a removed setting) is marked and can only be
    deleted. The `app.branding` rows are read-only here (their files are handled by phase 2).
- **Commands**: `setting:list [--workspace=] [--namespace=]`, `setting:set <key> <value>
  [--type=] [--workspace=]`, `setting:delete <key> [--workspace=]`, `setting:scoped:set
  <namespace> <key> <value> --scope=<level>[:<id>] [--workspace=]`,
  `setting:scoped:delete …`.
- **Not**: who changed a value (the bundle's tables have no author; the system admins' log is a
  separate item of "Proposed next").
- **Tests**: the bundle's own (list, delete, cache), the page (each action, a value of the wrong
  type refused, an orphan row), the commands.
- **Docs**: the bundle's README, console.md, workspaces.md (the console), settings.md.

Phase 3 depends on nothing of the others: it can be built in a worktree of its own at any time.

## Order

Four phases, each on its own branch, in this order: 0 (theme and language, which lays the
module, the chain and the three pages down), 1 (formats, on the same pages), 2 (branding, on the
workspace's page), 3 (the CRUD; or earlier, in parallel).

## Decisions (recommended option first)

1. **Where the account's choices live**: (a) the profile's columns, as today, null meaning
   "inherit"; (b) the bundle's scoped settings at a `user:<id>` scope. With (b) the bundle walks
   the workspace's whole chain before tenant 0's, so a workspace's value would beat the account's
   own choice stored at tenant 0: it would need a change of the resolver's order.
2. **Existing accounts**: (a) their null theme and language become "inherit" (no migration;
   today nobody sets a workspace's or the system's value, so nothing changes until someone does);
   (b) migrate them to `auto`, keeping "the device's / the browser's" even when a workspace
   chooses.
3. **Theme cards** as in the third screenshot (Light, Dark, Device, Inherit), without custom
   themes; the "interface size" of that screenshot is left out unless you want it.
4. **Automatic time zone**: (a) the browser's, from the `md_tz` cookie, UTC until it is known;
   (b) always UTC until someone chooses one.
5. **Formats**: (a) the closed lists above; (b) a free pattern too.
6. **Form inputs**: (a) native inputs, the time zone applied, the display left to the browser;
   (b) gridview's flatpickr in the forms too, so the date format and the first day of the week
   apply to typing as well (larger: every date input changes).
7. **SVG logo and favicon**: (a) accepted, sanitized and served with a restrictive CSP; (b) PNG
   and ICO only.
8. **Branding's reach**: (a) the workspace's pages and its sign-in page; the top bar shows the
   logo and the workspace's name; the console and the emails stay unbranded (the emails' logo
   could come later); (b) the emails too, now.
9. **Who changes a workspace's settings**: (a) a new permission `admin.settings` (given to the
   super admin role by `access:sync`); (b) `admin.metadata`.
10. **Where the CRUD is**: (a) the console only, every tenant (raw values can break a page;
    gridview's values already have their modal); (b) also the workspace's admin, for its own rows.
11. **The CRUD's access to the tables**: (a) a new API of the bundle (1.2.0), which keeps the
    cache right; (b) DBAL from the app (no bundle release, but a stale cache after a change).
