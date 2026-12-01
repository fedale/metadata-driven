# Settings: system, workspace and account

The theme and the language can be chosen at three levels. Each level either chooses a value or
inherits the one above it:

```
account (My account)  →  workspace (/admin/settings)  →  system (/console/settings)  →  automatic
```

- **Account**: a user's own choice, on [their account page](access.md#my-account--account) or in
  the account menu under their avatar. Accounts are global, so it is the same in every workspace.
- **Workspace**: the default for its members and for its pages before signing in (the sign-in
  page, the forgotten password). Changed on `/admin/settings` by whoever holds `admin.settings`.
- **System**: the default for every workspace that chooses nothing, and for the
  [console](workspaces.md#the-system-console). Changed on `/console/settings` by the system admins.
- **Automatic**: nobody chose. The theme follows the device's light or dark setting, and the
  language is the best match of the browser's languages (see [Languages](i18n.md#languages-of-the-users)).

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
| Language | One of the enabled languages (`en`, `it`) | The browser's language, else English |

## The pages

Each select starts with the choice that inherits, and names what it would give:

- On **My account**, the theme is a row of cards (each one drawn in its theme): **Workspace's ·
  Dark** (or **System's · …**, or **Default · Device's** when nobody above chose), **Device's**,
  **Light**, **Dark**. The language is a select with the same kind of first choice. Both save
  themselves as they change; the page comes back in the language chosen.
- On **`/admin/settings`**, under **Appearance**: the workspace's theme and language, the first
  choice being **System's · …** (or **Default · …**), then **Device's** / **Browser's**, then the
  values. The page is linked as **Settings** in the top bar, for whoever holds `admin.settings`.
- On **`/console/settings`**: the system's theme and language. Its first choice, **Device's** /
  **Browser's**, is automatic, since there is nothing above it to inherit.

The account menu under the avatar keeps **Light / Dark / Device** and marks the theme in use,
whether chosen or inherited.

## From the console

```bash
symfony console preferences:show                          # the default workspace's, the system's, what a member gets
symfony console preferences:show --workspace=acme
symfony console preferences:set theme dark --workspace=acme
symfony console preferences:set locale it --system        # every workspace that chooses none, and the console
symfony console preferences:set theme inherit --workspace=acme   # back to the system's
```

See [Console commands](console.md#preferencesshow-preferencesset).

## Where the values are kept

- The account's are in its profile, in `core.app_user_profile`: `theme` (`light`, `dark`, `auto`)
  and `locale` (an enabled locale, or `auto`). Null means the account inherits. Accounts that
  had chosen nothing before these settings existed simply inherit: as long as no workspace and no
  system value is set, they get what they got before (the device's theme, the browser's language).
- The workspace's and the system's are scoped settings of `fedale/setting-bundle` in
  `core.setting_scoped`: namespace `app.preferences`, scope `global`, with the workspace's number
  as `tenant_id` (0 for the system's). A value that is no longer offered (a language removed from
  `enabled_locales`) is ignored, so the level inherits again.

## Not yet

The plan in [internal/settings-plan.md](internal/settings-plan.md) continues with the formats
(time zone, date, time, number, first day of the week) at the same three levels, a workspace's
branding (colour, logo, pictures of the sign-in page, favicon, a public note), and a page on the
console to list and change every stored setting of `fedale/setting-bundle`.
