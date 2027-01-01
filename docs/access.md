# Users and permissions

Signing in is required on every page. What a signed-in user may do is decided by RBAC
permissions (`fedale/rbac-bundle`): roles, permissions, a role hierarchy and assignments, all stored
in the database and changed at runtime.

## The first administrator

```bash
symfony console access:sync                          # the permissions and the super admin role
symfony console user:create you@example.com --first-name=Ada --last-name=Lovelace   # asks the password
symfony console rbac:assign you@example.com ROLE_SUPER_ADMIN
```

Then sign in at `/login` (a page of its own, without the top bar). A super admin passes every check, including those of objects created
later.

## Users

A user is two records, one-to-one:

| Table | Holds |
|---|---|
| `core.app_user` | The login identity: email (unique, stored lowercase), password hash, active flag, last login, whether the password must be changed ([Accounts made for someone else](#accounts-made-for-someone-else)) |
| `core.app_user_backup_code` | The backup codes of [two-factor authentication](#two-factor-authentication), as SHA-256 hashes |
| `core.app_user_passkey` | The [passkeys](#passkeys): the public key of each, its name, when it was added and last used |
| `core.app_user_session` | One row per browser signed in, in any workspace or on the console ([Sessions](#sessions)) |
| `core.rememberme_token` | One row per "keep me signed in" cookie ([below](#keep-me-signed-in)) |
| `core.app_user_profile` | The person: first and last name (the name shown in the top bar), the language of the application (see [Languages](i18n.md#languages-of-the-users)), the theme (light, dark, or null for the system's), the version of the photo |

Passwords are hashed with Symfony's `auto` hasher and rehashed on sign-in when the algorithm or
its cost changes; at least 12 characters. An unknown and a deactivated user get the same error.

### "Keep me signed in"

The switch of the sign-in form keeps you signed in for two weeks on that browser, even after it
closes. Each such cookie is a row of `core.rememberme_token` (Symfony's persistent tokens), renewed
at most once a minute as it is used:

- Signing out deletes it, and so does signing its session out from anywhere else
  ([Sessions](#sessions)).
- Changing the password, or presenting it to another workspace, makes it fail, and a cookie that
  fails is deleted.
- A copy of the cookie used after the original was renewed (or the other way round) is taken for a
  stolen one: it fails and is deleted, and the account signs in again with its password.

### Two-factor authentication

Each account may turn it on, on its account page (**Two-factor authentication**): after the password,
every sign-in then asks for a code of an authenticator app (1Password, Aegis, Google or Microsoft
Authenticator…). It needs `SECURITY_TOTP_KEY` (see [Getting started](getting-started.md#sessions)):
without it the page says it is not available.

- **Turning it on**: a QR code to scan with the app, or its setup key to copy, then the password
  and the code the app shows, in six boxes (pasting fills them). Then **10 backup codes**, shown
  once: copy or download them, and keep them apart from the phone. Each signs in once instead of a
  code. Every other session of the account is signed out, with its "keep me signed in" cookie:
  only this one goes on.
- **Signing in**: the password, then the page of the code (or **Use a backup code**), on the
  system console as in a workspace. The sign-in
  is complete, its [session](#sessions) registered and its "keep me signed in" cookie made, only
  once the code is right. Five codes every five minutes per account, then it waits; a code is used
  once, even within its 30 seconds. **Cancel** signs out.
- **Don't ask again on this device for 30 days**: a trusted device skips the code. **Trusted
  devices → Forget them all** on the account page, or a new password, asks on all of them again.
- A "keep me signed in" cookie signs in without a code (it was given at the sign-in that made it);
  so does the account page signing a session in again after it saved a name or a password.
- With [one session per account](#one-session-per-account), the dialog comes after the password,
  then the code; the other sessions are signed out once the code is right.
- **Make new backup codes** (the old ones stop working) and **Turn it off** ask for the password,
  in a dialog (without JavaScript, the two forms show on the page). The page shows the state
  (**On** / **Off**), since when, and the backup codes left.
- **A lost phone and lost backup codes**: a system admin runs `user:2fa:disable <email>`
  ([Console](console.md#user2fadisable)); the password alone then signs in.
- The app's key is kept in `core.app_user`, encrypted with `SECURITY_TOTP_KEY` (sodium). Without
  that key, or with another one, the keys stored before cannot be read: those accounts' sign-in
  fails, after the password, with "Two-factor authentication cannot be checked on this
  installation", until the key is back or a system admin runs `user:2fa:disable`.

### Deleting your account

The last entry of the account's sidebar, **Delete account** (`/account/delete`), opens the
**Danger zone**: a red box with the form, "This action cannot be undone". Its **Delete account**
button stays disabled until the account's email is typed (any case); the password is asked too (a
session left open on a shared computer is not enough).

- **Refused** while the account is the only super admin of a workspace (give the role to someone
  else first, from the roles page or `rbac:assign`), or the only system admin (`system:admin grant`
  someone else). The dialog's page says which.
- **Deleted, at once and for good**: the account and its profile and photo, its memberships, its
  roles and permissions in every workspace, its sessions and "keep me signed in" cookies, its
  two-factor authentication and backup codes, its notifications, its [personal
  tokens](api.md#personal-tokens--accountapi-tokens), its password resets, the invitations to its
  email. The [API keys](api.md#a-key-follows-its-makers-rights) it made are revoked, still listed
  on the keys page. The session is signed out, on the login page; an email tells the
  address, in the account's language.
- **Kept**: its [messages](messages.md#when-someone-leaves) in the conversations others are in, by "Deleted
  account"; the records it created (their `created_by` keeps its id, which no page shows yet), and
  its email as text where the workspace's history holds it (the workflows it made, the imports it
  ran, the invitations it sent).
- The same address may sign up, or be invited, again: it starts with nothing of the account before.
- A system admin deletes an account from the command line, without its password and with the same
  refusals: `user:delete <email> --force` ([Console](console.md#userdelete)).

### Deactivating an account

A system admin deactivates an account from the system console, on the page of a workspace it is a
member of (**Deactivate account**), or from the command line with `user:deactivate <email>`
([Console](console.md#userdeactivate-useractivate)). It applies to the whole installation, accounts
being shared by every workspace:

- its sessions end at once, in every workspace and on the console, and so do its "keep me signed
  in" cookies;
- it signs in nowhere: the sign-in page answers as for a wrong password;
- it gets no password reset, and accepts no invitation;
- the [API keys](api.md#a-key-follows-its-makers-rights) it made and its personal tokens stop working, and so do the
  workflow steps acting as a role (`act_as`) of the workflows it activated
  ([Workflows](workflows.md#permissions)).

Nothing of it is deleted, unlike [deleting it](#deleting-your-account): its profile, its
memberships and its roles stay, and **Activate account** (or `user:activate <email>`) brings it back
as it was. A workspace's admins see the account among their members, and can't change this: only
the system does. The only system admin who can sign in is never deactivated, and a system admin
doesn't deactivate their own account from the console.

### Passkeys

A passkey signs in with the device's fingerprint, face or PIN, instead of the password **and** the
code of [two-factor authentication](#two-factor-authentication): the device checks who is using it,
so it is two factors by itself. Each account adds its own, as many as it wants; its password keeps
working, and is the way back in when a device is lost.

- **Adding one**: **Add a passkey** on the account's security page, with a name and the password;
  the browser then asks where to keep it (this device, a password manager, a phone, a security key).
  The page lists the passkeys, when each was added and last used, and renames or removes them.
  Removing one here does not delete it from the device: it only stops signing in.
- **Signing in**: **Sign in with a passkey** on the sign-in page, on the system console too. No email
  to type: the device offers the accounts it has. **Keep me signed in** counts for it as for the
  password, and who may sign in is the same (an active member of the workspace, a system admin on
  the console). With [one session per account](#one-session-per-account) the same dialog asks first.
- **Where they work**: a passkey belongs to the installation's base host (`WORKSPACE_BASE_HOST`), so
  one works in every workspace on a subdomain of it and on the console. It does **not** work on a
  [workspace's own domain](workspaces.md): the browsers refuse it, so the button is not shown there
  and none can be added. **Changing `WORKSPACE_BASE_HOST` makes every passkey useless**: the
  accounts sign in with their password and add new ones. The site must be served over https (but on
  `localhost`), and the base host must be a name, not an IP address. With a base host of one label,
  as `localhost` in development, they work on that host only, not on `acme.localhost`: the browsers
  refuse it. `WORKSPACE_BASE_HOST=app.localhost` tries them on subdomains.
- The console's own account page does not manage them: use a workspace's.
- **An email** tells the account's address of each passkey added, and what to do if it was someone
  else.
- **A [forgotten password](#a-forgotten-password--passwordforgot) reset removes every passkey**: it is
  how an account is taken back, and a passkey added by whoever held it would sign them in again.
  Changing the password on the account page, after the current one, keeps them, and the page says to
  remove any you don't recognize.
- The buttons need JavaScript, and a browser that has passkeys; they stay hidden otherwise.
- A [portal](portal.md)'s users have none yet.

### Sessions

Every browser signed in is a **session**, a row of `core.app_user_session`: the account, the workspace
(or the console), when it started, its last request, until when it may still be in use, its "keep
me signed in" cookie if any, and where it came from: the IP **truncated** (an IPv4 address to its
/24, an IPv6 one to its /48) and the browser's user agent.

- A session **may still be in use** until its PHP session can expire, `session.gc_maxlifetime` (24
  minutes by default) after its last request, or, with "keep me signed in", until that cookie does
  (two weeks). Its last request is written once a minute at most.
- A session is **revoked** when it signs out, when the password changes (every session of the
  account), when the account is removed from the workspace (its sessions there), and with [one
  session per account](#one-session-per-account) when the account signs in elsewhere. A revoked
  session is signed out at its next request, and its "keep me signed in" cookie is deleted.
- Signing in again in the same browser (the account page saves the name) keeps its session; so does
  a "keep me signed in" cookie signing in once the PHP session has expired.
- The sessions opened before the registry get a row at their next request.
- **Where they're kept**: `SECURITY_SESSION_REGISTRY`, `postgres` by default (`core.app_user_session`),
  or the DSN of a Redis server (`redis://localhost:6379`, `rediss://…` with TLS; one server, not a
  cluster), its keys under `md:` (`app.session.redis_prefix`). In Redis a session also expires on
  its own 30 days after it ended. Switching from one to the other starts empty: every session
  open is signed out at its next request. The "keep me signed in" tokens stay in PostgreSQL. Where PHP
  keeps the sessions themselves is another setting, `SESSION_DSN` ([Getting
  started](getting-started.md#sessions)).
- The account page lists the sessions in use and signs out the ones you choose
  ([Your sessions](#my-account--account)).
- `user:sessions:gc` deletes the rows revoked or past their lifetime more than 30 days ago
  (`app.session.keep_days`), and the tokens of the cookies that have expired: run it every day
  ([Console](console.md#usersessionsgc)).

### Users and workspaces

Users are global: one email, one password, one profile, whichever [workspaces](workspaces.md)
they work in. A **membership** (`core.workspace_membership`) lets a user sign in to a workspace:

- Signing in to a workspace you're no member of fails with the same error as a wrong password.
- A session belongs to the workspace it was opened in: you sign in to each workspace on its own, even
  when you're a member of several. The user is loaded again on every request, so a session whose
  membership was removed, or one replayed on another workspace's host, is signed out at its next
  request. A "keep me signed in" cookie, likewise, signs you in to its own workspace only: presented
  to another, it has leaked, and stops working everywhere.
- Roles and permissions are per workspace: each workspace has its RBAC tables. Being an admin in one
  workspace gives nothing in another. Run `rbac:*` with `--workspace=<slug>` for a workspace other than the
  default one.
- A user who's a member of two workspaces or more gets links to the others in the top bar.

```bash
symfony console workspace:member:add acme anna@example.com      # Anna may sign in to acme
symfony console rbac:assign --workspace=acme anna@example.com ROLE_PET_READER
symfony console workspace:member:list acme
symfony console workspace:member:remove acme anna@example.com   # her sessions there end
```

The `workspace:member:*` commands work for the workspace their first argument names. Removing a member
leaves their roles in the workspace, unused until they're a member again.

### System admins

System admins sign in to the system console, `console.<base host>`, to manage the
workspaces (see [Workspaces](workspaces.md#the-system-console)); in a workspace, **System
console** in their account menu leads there. `system:admin grant|revoke <email>`
makes them, from the command line only; there they hold `ROLE_SYSTEM_ADMIN`, and nothing in any
workspace they're no member of. Signing in, everywhere, is throttled: five tries a minute per address
and email. With [one session per account](#one-session-per-account), signing in to the console
signs the account out of the workspaces too, and the other way round.

### The members page — `/admin/members`

The same, from the admin, for whoever holds `admin.members` (or the super admin role), in each
workspace: linked from the top bar as **Members**. **Members**, in the admin's sidebar, opens to
a page each: **Members** (`/admin/members`, the list, with each one's roles), **Invitations**
(`/admin/members/invitations`: first the form inviting someone, then those pending with the roles
they carry, to revoke, and the link of one just sent; **Add member** over the members leads there)
and **Create account** (`/admin/members/create`, an account made for someone:
see [Accounts made for someone else](#accounts-made-for-someone-else)).

- **The members** of the workspace: name, email, roles, last sign-in. Members of other workspaces
  aren't listed.
- **Invite someone** by email. The invitation's link goes to them by email, in your language,
  and is shown to you once too, to pass on if the email doesn't arrive (an address that receives
  no mail, or email not set up: see [Getting started](getting-started.md#email)); it lasts 7
  days, and pending invitations are listed, to revoke. You send at most 20 invitations an hour. Whoever opens it at
  `/invitation/…` joins the workspace and is signed in: with the password of their account if the
  email has one, or choosing a password (12 characters at least) and their name. Five wrong
  passwords burn the invitation, and an account gets five tries a quarter of an hour whatever the
  invitation, so inviting again gives no more guesses. One invitation per email at a time: your
  new one replaces yours, another admin's must be revoked first; a member can't be invited.
  Revoking an invitation takes back the super admin role the console gave to the email ahead of
  the acceptance (see [Workspaces](workspaces.md#the-system-console)), if you hold that role
  yourself and the email isn't a member already.
- **Roles**: a checkbox per role of the workspace, saved per member. Permissions assigned directly
  with `rbac:assign` are left alone.
- **Remove** a member: they can no longer sign in here, and their session ends at its next
  request.
- **Your own row can't be changed**: another admin changes your roles or removes you, so no one
  locks themselves out.
- **You give only what you have**: you can give and take only the roles you hold yourself
  (a super admin holds them all). A member holding a role you don't, or a permission assigned
  to them directly that you don't hold, is out of your reach: you
  can't change their roles, remove them, or add them back once removed (a removed member keeps
  their roles here). Managing members never makes anyone more powerful than the admin doing it.

Accounts are shared by every workspace, so the page tells you nothing about the email you invite:
the answer, and the email sent, are the same whether it has an account or not, and no name shows until the invitation
is accepted. Only opening the link yourself would show whether it asks for an existing password,
and each try costs an invitation. A former member invited back by an admin who doesn't hold all
they had here comes back without it.

### `user:create`

```
user:create [--first-name=…] [--last-name=…] [--password=…] [--must-change] [--send-link] <email>
```

Without `--password` the password is asked, hidden (prefer it: an option ends up in the shell
history). The user becomes a member of the command's workspace (the default one, or
`--workspace=<slug>`), and starts with no permission there: assign a role or a permission. An email
that exists already is refused: add that user to another workspace with `workspace:member:add`.

The password is the account's own, as the first administrator's is. For an account made for
someone else (see [Accounts made for someone else](#accounts-made-for-someone-else)):

- `--must-change`: the password given must be changed at the first sign-in;
- `--send-link`: no password at all, a welcome link to choose one goes to the address, and is
  printed too, for an address that receives no mail (it can't be combined with the other two).

Any signed-in user picks their language in the top bar (`POST /account/locale`), and switches
between the light and the dark theme with the button at its end (`POST /account/theme`); no
permission is needed. Both are kept in the profile (`core.app_user_profile`, columns `locale` and
`theme`), so they follow the user to every browser and every workspace.

### My account — `/account`

Every signed-in user, in any workspace and on the console, reaches their account from the account
menu, opened by their avatar at the right end of the top bar. The menu shows their name and address,
**Profile** (`/account`) and **Settings** (`/account/preferences`, at **Notifications**), the language
(**EN / IT / FR / ES / DE**), the theme (**Light / Dark / Device**, saved at once; the one in use is marked,
whether chosen or inherited) and **Sign out**.

The account is a page each, in a sidebar on the left (above the content on a narrow screen), the
one open marked: **Profile** (`/account`), **Preferences** (`/account/preferences`), **Security**
(`/account/security`; the second factor's pages mark it), **Your sessions** (`/account/sessions`),
**API tokens** for whoever holds `api.tokens` ([Personal
tokens](api.md#personal-tokens--accountapi-tokens)) and **Delete account** (`/account/delete`, not
on the console). Each setting is a row: its title and description, then its controls (one below the
other on a narrow screen). A form saved comes back to its own page.

- **Profile**, saved together by **Save profile**:
  - **Photo**: **Upload a new one** picks a JPEG, PNG or WebP picture, 5 MB at most, shown at once
    in place of the current one; saved with the profile, cropped to a centred square (and turned
    upright, as a phone's photo says); shown in the top bar, on the members page and here. A
    picture refused leaves the name unsaved too (the page keeps what was typed). **Remove** goes
    back to the initials of the name, at once. Kept as two WebP squares (256 and 64 pixels), not
    the original, in the `account_photos` storage; served to the signed-in only, at an address
    that changes with the photo.
  - **Name**: first and last name, the name shown everywhere (accounts are global: every workspace
    sees the change).
- **Preferences**, saved as they change, with a short "Saved" (without JavaScript, each has its
  **Save** button):
  - **Theme**, a card per choice, each drawn in its theme: the default, the workspace's or else
    the system's (**Workspace's · Dark**; **Default · Device's** when neither chose one),
    **Device's** (the light or dark setting of the device, whatever the workspace's), **Light** or
    **Dark**. The page switches at once. The account menu of the top bar sets it too.
  - **Language**: the default (the workspace's, else the system's), **Browser's**, or one of the
    enabled languages; the page comes back in it. The account menu sets it too. See
    [Settings](settings.md).
  - **Formats**: the time zone, the date, time and number formats and the first day of the week,
    each a select whose first choice inherits; the page comes back with them. When the time zone
    in use is not the device's, **Use it** chooses the device's. See [Settings](settings.md#the-settings).
  - **Notifications**: **Also by email** sends every [notification](notifications.md) of every
    workspace to your email too, not only to the bell (off by default).
- **Security**: the email, the password, the [passkeys](#passkeys), [two-factor authentication](#two-factor-authentication)
  and, while it is on, the trusted devices.
- **Email**: **Change email** asks for the new address and your current password, and mails a
  link to the new address; it works a day, once, and nothing changes until it's followed. The old
  address is told of the request at once: changing the password (or resetting it) cancels a
  pending change, and so does a new request or the account deactivated. The answer is the same
  when another account has the address (no link is sent then, the notice still is): the page
  tells no one who else has an account. The link's page changes the email with its button (opening the
  link alone changes nothing, as a mail scanner opens links). Then:
  - the account signs in with the new address, verified (OpenID Connect's `email_verified`);
  - every session and "keep me signed in" cookie ends, and the trusted devices are forgotten;
  - a password reset or welcome link still pending stops working: it went to the old address;
  - what the account had by its email follows it, in every workspace: its roles and permissions,
    personal tokens, the workspace keys and applications it made, notifications, assistant
    conversations, package drafts, background imports, the workflows it activated or triggered,
    the invitations it sent or had pending, and the records' history;
  - the applications it allowed must be allowed again (their tokens name the old address);
  - a notice goes to the old address, so its owner learns of a change they didn't make.

  An email typed by hand somewhere (a workflow notifying a member by address, a record field
  filled from `$CURRENT_USER.email`) stays as it was: edit it. Five tries of the password a quarter
  of an hour, shared with **Change password**.
- **Password**: **Change password** opens its form: the current one, then the new one twice (12
  characters at least). Five wrong
  current passwords a quarter of an hour, then it waits: a session left open is no way to guess
  it. Changing it ends every other session of the account, on other devices and in other workspaces,
  and its "keep me signed in" cookies; this one goes on.
- **Your sessions**: where the account is signed in now, in every workspace and on the console,
  this one first: the device ("Firefox on Linux", from the browser's user agent; "Unknown browser"
  when it names none of the common ones), the workspace (or **System console**), the truncated
  address, when it signed in and when it was last active. **Sign out** on any other row signs that
  session out at its next request, with its "keep me signed in" cookie; **Sign out all other
  sessions** does so for all of them. This session signs out with **Sign out** in the account menu. See
  [Sessions](#sessions).

### Accounts made for someone else

An account can be made for someone else, ready to use: by a system admin on the console
(**Accounts**, see [Workspaces](workspaces.md#the-system-console)), for any workspaces and with
its roles there; by a workspace's admin, for their workspace only (**Create account** on the
members page, [below](#from-the-members-page)); or from the command line (`user:create --send-link` or `--must-change`,
[above](#usercreate)). Its password is never its
own at first, so the person chooses one before anything else:

- **A welcome link** (no password given): the address gets an email, "Your account is ready",
  with a link to choose the password. It works **once, for a week**, on the workspace's host
  (the console's for an account of no workspace). Until then the account holds a random password
  nobody knows, thrown away as soon as it was hashed: nobody signs in with it. A lost or expired
  link is replaced by [Forgot your password?](#a-forgotten-password--passwordforgot).
- **A password given** (typed or generated by whoever made the account): the first sign-in leads
  to **Choose your password** (`/account/password/change`), and every page leads back there until
  it's done: the password given, then the new one twice. Signing out stays possible. The same on
  the console. With two-factor authentication, the code comes first.

`core.app_user.password_change_required` marks such an account, in both cases, until it chooses
its password (from the welcome link, a reset or that page).

Every account created, these and those of the invitations, runs the system admins' workflows on
`user_created` (see [Workflows](workflows.md#the-system-admins-workflows)).

#### From the members page

**Create account** (`/admin/members/create`, the same permission as the members page): email,
names, a welcome link or a password (**Generate** writes one), and roles among those you may give
(the rule of [the members page](#the-members-page--adminmembers): those you hold, or whose every
permission you hold). The account is a member of this workspace only; there is no way to name
another. It counts against the same 20 an hour as the invitations.

Accounts are shared by every workspace, and an admin never sets the password of one that exists.
So **an address that has an account already** (here or in another workspace) gets an
**invitation** instead, and the page says so: nothing of the account changes, its password stays
its own (a password you typed is not used: the form's help says so), and you land on
**Invitations** with its link. The roles you ticked travel with the invitation
(`core.workspace_invitation.roles`, shown in the list) and are given when it is accepted, added
to those held here when you may change the member's roles, in place of them otherwise; revoked or
expired, it leaves nothing behind. A former member's assignments you don't hold all of don't come
back, as with any invitation of yours.

### A forgotten password — `/password/forgot`

**Forgot your password?**, next to the sign-in button, in every workspace and on the console
(accounts are global): enter the email, and if an active account has it, a link to choose a new
password goes to it, in the account's language. The page answers the same whether an account has
the address or not.

- The link works **once, for an hour**; asking again replaces it, and so does it a pending
  welcome link. Only its SHA-256 is stored (`core.app_user_password_reset`, whose `kind` tells a
  reset from a welcome link).
- The new password twice, 12 characters at least. Saving it ends every session of the account and
  its "keep me signed in" cookies, everywhere, and removes its [passkeys](#passkeys); then you sign
  in with it.
- Three requests a quarter of an hour per address, and per IP (`password_reset_request`): the page
  is no way to mail an address over and over.
- The emails go through the worker: without it, or without email set up (see
  [Getting started](getting-started.md#email)), none arrives. An email that can't be sent is
  written to the application's log, and the page says nothing of it. Whoever runs the installation
  can give the account a new password with `user:password <email>`
  ([Console](console.md#userpassword)).

## Permissions

The application checks these RBAC items:

| Item | Type | Grants |
|---|---|---|
| `record.<object>.read` | permission | The object's grid, search, export, record pages (read-only), picking its records in a relation, and downloading the files its records hold ([file fields](field-types.md#file)) |
| `record.<object>.create` | permission | Creating records |
| `record.<object>.update` | permission | Saving changes to records |
| `record.<object>.delete` | permission | Deleting records, and [bringing them back](history.md#bringing-a-deleted-record-back) |
| `record.<object>.share` | permission | Sharing records with others. Only the permission so far: you can give it, and no feature checks it yet |
| `admin.metadata` | permission | The admin UI (objects, fields, search, tables) — not the records; building and changing the model through the [MCP server](mcp.md#building-the-model) |
| `admin.members` | permission | The members page, `/admin/members`: who may sign in to the workspace, with which roles |
| `admin.roles` | permission | The roles page, `/admin/roles`: which permissions each role gives; a role's record permissions through the [MCP server](mcp.md#changing-the-model-in-place) |
| `admin.settings` | permission | The settings page, `/admin/settings`: the theme, the language, the formats, the branding and the grids' settings of the workspace (see [Settings](settings.md)); turning the [assistant in the application](assistant.md) on, `/admin/settings/assistant` |
| `admin.workflows` | permission | The workflows page, `/admin/workflows`: the workflows of the workspace, their versions and their runs (see [Workflows](workflows.md#permissions)) |
| `admin.history` | permission | The history page, `/admin/history`: every write of the workspace's records, as far as the other permissions let read them (see [A record's history](history.md#the-workspaces-history)); not needed for a record's own History panel |
| `admin.portal` | permission | The [portal](portal.md): an object's Portal page, `/admin/objects/<object>/portal` (whether its records sign in to the portal, its email field), and the Portal access card and column of its records (giving, deactivating, removing their access) |
| `admin.api` | permission | The API keys page, `/admin/api-keys`: making keys for the REST API, each acting as a role you may give, and revoking them, the members' personal tokens too (see [The REST API](api.md#api-keys--adminapi-keys)); the applications page, `/admin/api-apps`: turning OAuth applications on, registering and revoking them (see [Applications](api.md#applications-oauth-2--adminapi-apps)), and turning the [MCP server](mcp.md) on |
| `assistant.use` | permission | Talking to the [assistant in the application](assistant.md), once an admin turned it on: it acts as you, each change allowed by you first |
| `dashboards.personal` | permission | Making [dashboards of one's own](dashboards.md#dashboards-of-ones-own), on what one may read, seen by nobody else but whom one shares them with |
| `messages.use` | permission | Writing to the other members who hold it, and reading them, on `/messages` (see [Messages](messages.md)); a conversation is read by its participants only, whatever else one holds. Over the [REST API](api.md#messages) too, for a token or an application given the messages |
| `api.tokens` | permission | Your own personal tokens for the REST API, `/account/api-tokens`, each acting as you (see [Personal tokens](api.md#personal-tokens--accountapi-tokens)); allowing applications such as claude.ai to act for you (see [Applications](api.md#applications-oauth-2--adminapi-apps)) |
| `field.<object>.<field>.read` | permission | Reading a field restricted for reading, on top of `record.<object>.read`; made when the field is restricted, removed when its restriction is lifted (see [Restricting a field](#restricting-a-field)) |
| `field.<object>.<field>.write` | permission | Writing a restricted field, on top of `record.<object>.create` or `update` (and its `read`, when it is restricted for reading) |
| `workflow.<workflow id>.run` | permission | Running a manual workflow, from a record's page; calling a workflow on `called` from another one, for whoever activates it (see [Sub-workflows](workflows.md#sub-workflows)); created when a manual or called version of it is activated, removed with the workflow (see [Manual workflows](workflows.md#manual-workflows)) |
| `ROLE_SUPER_ADMIN` | role | Everything, now and in the future |

The five permissions of an object are created with it (by the admin or the console). `access:sync`
creates whatever is missing, for objects created before access control existed, or before an
action did (`share`: run it once in each workspace, `workspace:run -- access:sync`); it never
removes anything. Renaming an object renames its permissions, and the roles and users holding them keep
them; purging an archived object removes them (see [Renaming and archiving](lifecycle.md)).

A user without `read` does not see the object on the home page; without `create` the grid has no
"New" button; without `update` a record opens read-only; without `delete` it has no "Delete"
button. Every action is checked on the server as well (403).

Where objects meet:

- The "related records" lists of a record only show the objects the user may read.
- A related record's label is its own data: the grid, a many-to-many list and a record's form
  show it to whom may read its object. Anyone else sees the record named by its id
  (`#0190a1b2`), as a record without a label, and searching on that relation finds nothing. A
  rollup over records they may not read has no value.
- A deletion that cascades (a relation with `onDelete: cascade`) needs the `delete` permission of
  every object it can reach; otherwise it is refused, and nothing is deleted. Clearing references
  (`set_null`) is part of the deletion and needs no extra permission.
- The [settings of the grids](settings.md#the-grids) change them for every user: an object's, on
  its grid and its admin pages, need `admin.metadata`; the workspace's need `admin.settings`.

### Restricting a field

A field follows its object's rights: whoever reads the records reads it, whoever creates or
changes them writes it. An admin may **restrict** it, on the field's page in the admin
(**Who reads and writes it**) or with `metadata:field:restrict`:

- **For writing**: everyone reading the records reads it; only a holder of
  `field.<object>.<field>.write` writes it. "Anyone reads the order, only the managers change
  its discount."
- **For reading and writing**: only a holder of `field.<object>.<field>.read` reads it, and of
  both permissions writes it. "The clerks see the employees, not their salary."

The permissions are made with the restriction, and given on [the roles
page](#the-roles-page--adminroles), under their object. Without them:

- **A field you may not read** is nowhere: no column in the grids (a grid view naming it, joining
  it in a virtual column or sorting on it opens without it), no filter, sort or search on it, no
  value in an export, no control in a record's form or in a form of several objects (its token in a
  layout is dropped), no column of an import to fill it, no download of a file it holds. A formula
  or a rollup reading it is restricted for reading as much, automatically: `salary * 12` is no
  way round a hidden salary. The record's other values, and the "related records" through a
  relation you may not read, are left out the same way.
- **A field you may not write** is shown disabled ("Only some roles may change it.") and keeps its
  value: a new record takes its default. A value for it is refused by name ("You may not change
  this field."), and so is a change that would empty it through a [condition](field-types.md#conditions)
  ("This change would empty a field you may not change."). A status you may not write offers no
  transition.

Refused, with their reason: a system field; a computed field for writing (nobody writes it); a
required field without a default (whoever may create records must fill it in: give it a default
first); for reading, a field any label field reads, itself or through a formula or a rollup (a
label names its record wherever a relation points at it: choose another label field first).

A record's [history](history.md#who-sees-what) follows the same rights, today's: a field you may
not read is left out of its past changes too.

A [package](packages.md#the-format) carries a field's restriction, and its roles the permissions
of restricted fields: both are installed, upgraded and exported with the rest.

Commands, the workflows run after a write and package installs act as no one: nothing is
restricted for them. A workflow run for a user (a manual run, the editor's test, a run before
their write) reads and writes as the user, a step acting as a role as the role (see
[Workflows](workflows.md#permissions)). The admins of the model (`admin.metadata`) still see the field and its
definition: a restriction hides values, not the field's existence.

## Roles

### The roles page — `/admin/roles`

Whoever holds `admin.roles` (or the super admin role) defines the workspace's roles from the admin,
linked from the admin's sidebar as **Roles & Permissions**, which opens to **Roles**
(`/admin/roles`, the list), **Add role** (`/admin/roles/new`) and **Permissions**
(`/admin/roles/permissions`: every permission of the workspace, grouped as on a role's form, with
its description and the roles giving it themselves). A new role (its name typed after a fixed `ROLE_`, in capitals, digits
or underscores, a `ROLE_` pasted anyway not doubled; a description; its permissions), a role's permissions changed, a role deleted.

A role's permissions, on its page and on Add role, are a grid: a row per object, a column per
action (**Create**, **View**, **Edit**, **Delete**, **Share**), each cell deny (a red no-entry
sign), allow (a green check) or custom (an orange icon: allowed, with conditions). Click a cell
(or press Space or Enter on it) and choose **Allow**, **Deny** or **Custom…**, then Save; without
JavaScript a click toggles between deny and allow. A permission you don't hold is
in the grid all the same, greyed and denied: you can't give it. Hover an object (or tab into
its row) and **all** / **none** appear beside its name: they allow or deny every action of that
object you can give. **Reset to default**, at the grid's foot, puts the whole form back as the page
opened, before you save. **Share** is `record.<object>.share`; an object older than it has a
greyed cell until `access:sync` creates it. Below the grid, **Other permissions**: the admin's pages, running
workflows, and each object's [restricted fields](#restricting-a-field) ("Employees: Salary,
read"), as checkboxes. Members get roles on
[the members page](#the-members-page--adminmembers). Below the members' roles, the page lists the
[portal roles](portal.md#portal-roles), given to the people who sign in to a portal, never to
members: **Add portal role** makes one, offered the objects' and the fields' permissions only. Defining roles never gives more than you have:

- a role gets only **permissions you hold**;
- you change a role only when you hold every permission it gives, and everyone holding it
  holds nothing you couldn't give yourself: members, and those who aren't (a removed member
  keeps their roles; an invited admin gets theirs ahead of their account); through the hierarchy
  too (a role contained in another counts as that one, its holders as its);
- you delete a role only when, on top of that, no one holds it and no role contains it;
- a role includes only roles you could give someone, never itself or a role including it; one it
  includes already that you couldn't give stays in it, shown and not changed;
- the super admin role is never changed here, nor included in another.

**Included roles**, above the grid on both pages, are the roles this one includes: it gives
everything they give, through the roles they include in turn, today and as they change, with their
[conditions](#conditional-permissions). Of ten roles made already, an eleventh can include three and
give what the three give, with permissions of its own or none. Including only adds: a role can't take
away what an included one gives. Where several give the same action, the widest wins: one giving it
with no condition gives every row.

The grid marks what comes from them with an arrow, green, or orange when it comes with conditions:
in the place of the deny sign where the role's own cell is denied, small in the corner of an allowed
one. Hover the cell to read which role gives it; the marks follow the roles as you tick them, before
you save. **Deny** on such a cell takes away the role's own permission only: to lose the rest, take
the role out of the included ones. A role included in another isn't deleted until it is taken out.

On the members page you give a role you hold, or one all of whose permissions you hold: giving it
then gives nothing you don't have. The super admin role only a super admin gives.

### Conditional permissions

**Custom…** opens the cell's conditions page (`/admin/roles/<role>/permissions/<object>/<action>`,
a saved role's): the role is allowed the action, with conditions. Each part applies where the
action has it; a part left empty puts no condition.

| Part | What it says | Actions |
|---|---|---|
| **Rows** | The records the action reaches: a rule on the object's fields and on variables, built with the rule editor. No condition: every record. | View, Edit, Delete, Share |
| **Fields** | The fields the action reaches. All ticked: every field, those added later included. | View, Create, Edit |
| **Field validation** | A rule the record must match after the write. | Create, Edit |
| **Field presets** | The value a write gives a field left empty: a fixed value, or a variable typed as `$NAME` (`$CURRENT_USER`, `$TODAY`). | Create, Edit |

A rule compares a field, or a variable, with a value or a variable, in groups of **All of these
conditions** (and) or **Any of these conditions** (or), nested: "Owner email is
`$CURRENT_USER.email`", "Current user's roles contains `ROLE_SALES`". The variables:

| Variable | Value |
|---|---|
| `CURRENT_USER` | The member signed in: their id |
| `CURRENT_USER.email` | Their email |
| `CURRENT_USER.roles` | Their roles, those assigned and those these contain: "is in this group" is a role |
| `NOW`, `TODAY` | The moment, and the date |
| `MY_RECORD.<object>` | The record of the [portal user](portal.md#my_recordobject--what-is-theirs) signed in to that object's portal: its id. One per portal object |

An API key, or a run with no one signed in, has no current user: a condition on one of those
variables is false for it. A portal user has no `CURRENT_USER`, and a member no `MY_RECORD`. Rows can't be chosen on a tags field (a list); field validation can.

On the grid a custom cell shows the orange icon, its conditions in its tooltip, and a red dot when
a condition names a field deleted since: check it. **Allow** turns it to plain allow and
**Deny** denies it; either drops its conditions when you save. **Remove the conditions**, on the
conditions page, keeps the permission on every row and field. A role's conditions follow it when
it's renamed and go when it's deleted; they follow an object or a field renamed (a portal object
renamed renames its `$MY_RECORD.<object>` in them too), and a deleted field leaves the field lists and presets (a rule keeps naming it, and is flagged as above).

You set conditions, or plain allow, only on an action **you hold with no condition yourself**:
a narrower right can't hand out a wider one. Conditions aren't exported with a package's roles.

The same holds wherever a right is handed out: giving a member a role, making an API key,
activating a [workflow](workflows.md#permissions). A role giving an action you hold with conditions
only isn't yours to give, nor can you change a member who holds it. A role you hold yourself you
may give: its conditions go with it.

#### What View's conditions do

The conditions on **View** apply wherever records are read for someone: a member signed in, an
API key (as its role), an import (as whoever started it), a workflow's step acting as a role (as
that role).

- **A record out of the rows** is as good as deleted: left out of grids and their counts, exports,
  bulk selections, the API's lists and searches, relation pickers, a record's "referenced by"
  lists, the history of every record, and file downloads. Its page, its history and the API's
  `GET` of it are a 404, never a 403: its existence isn't told.
- **A related record out of the rows** is named by its id, as a record of an object you may not
  read; a rollup counts and sums the related records in your rows only, and the search doesn't
  match a label you may not see.
- **A field out of the list** is left out as a field restricted for reading is: not shown, not
  exported, not filtered, sorted nor searched on. A field restriction still applies on top of the
  list. A formula or a rollup you leave in the list shows what it computes, from whatever fields.
- **Several roles**: a record is in your rows when **any** of your roles giving View lets it in;
  one role allowing View with no condition opens every row. The fields are those of every list,
  added up; one role with every field ticked opens them all. The super admin, and a member given
  `record.<object>.read` directly, skip the conditions.
- **With no one signed in** (a console command, a workflow run in the background that acts as
  no role), every row is read, as no permission is checked either.

A row condition that can't run, such as one naming a field deleted since, selects no row: a
condition fails closed, never wider.

#### What the writes' conditions do

The conditions on **Create**, **Edit** and **Delete** apply to every write made for someone: a
form, the API, an import, a status transition, a workflow's step acting as a role. A write passes
when **one** of your roles giving the action allows all of it; a role allowing the action with no
condition at all lets every write through.

- **Rows** (Edit, Delete): the record must be in the role's rows. On a record out of them the
  page is read only, without its Delete button; an edit is refused ("Your role may not change
  this record"), and so is a delete. An edit must leave the record in the role's rows too: you
  can't edit a record out of your own reach (handing it to someone else, say).
- **Fields** (Create, Edit): every field you change is in the role's list. The form offers the
  fields of your roles' lists only; a field sent unchanged, as a form or an API client sends
  them, isn't a change. A value a preset sets is the system's, not yours.
- **Field validation** (Create, Edit): the record after the write must match the rule, or the
  write is refused with the rule in words. A rule on a field left empty fails unless it says
  so ("Weight is empty, or is less than 80").
- **Field presets** (Create, Edit): a field the input leaves empty takes its preset, before the
  defaults and the validation; on an edit, only a field still empty in the record too. Every
  role allowing the write gives its presets, the first role's (by name) when two preset one
  field.

The conditions apply to the record written itself: the junction rows of a many-to-many field
and the records a delete cascades to need their own permissions, as before. With no one signed
in (a console command, a workflow run in the background that acts as no role), nothing is
checked.

> **Share isn't there yet.** Records can't be shared: the conditions on Share are saved, and their
> page says so; they'll apply when sharing does.

### A package's roles

A [package](packages.md#roles) can bring roles: installed with it, assigned to no one, listed
here like any other role, their label (and description, after " — ") as their description. Give
them to members on the members page. You may add permissions to one, even `admin.*` ones, or
child roles of your own: an upgrade of the package keeps them. A role the package's new version
drops stays here, with its members.

### From the command line

Roles are groups of permissions and of other roles, defined at runtime with the commands of the
bundle — no code, no `security.yaml`:

```bash
# A reader of pets, and an editor who is also a reader
symfony console rbac:item:add ROLE_PET_READER --type=role
symfony console rbac:child:add ROLE_PET_READER record.pet.read

symfony console rbac:item:add ROLE_PET_EDITOR --type=role
symfony console rbac:child:add ROLE_PET_EDITOR ROLE_PET_READER
symfony console rbac:child:add ROLE_PET_EDITOR record.pet.create
symfony console rbac:child:add ROLE_PET_EDITOR record.pet.update

# Give it to a user; a permission can also be assigned directly
symfony console rbac:assign anna@example.com ROLE_PET_EDITOR
symfony console rbac:assign anna@example.com record.contact.read

# Check
symfony console rbac:list-assignments anna@example.com
symfony console rbac:check anna@example.com record.pet.update
```

Changes apply on the next request. A **permission** assigned or revoked works at once, without
signing in again. A **role** changed (`ROLE_SUPER_ADMIN` above all) signs the user's sessions out:
Symfony fixes the roles of a session at sign-in, so a revoked role would otherwise keep working
until logout. A user signed in with "remember me" is signed back in at once, with the new roles;
the others sign in again. Assignments are keyed by the user's email.

Other commands of the bundle: `rbac:list-items`, `rbac:revoke`, `rbac:item:remove`,
`rbac:child:remove`, `rbac:cache:clear` (after editing the `auth_*` tables by hand; it clears the
cache of the command's workspace, so `--workspace=<slug>` for another one).

### One session per account

Off by default: an account may be signed in on several devices and browsers at once. With
`SECURITY_SINGLE_SESSION=1` (in `.env.local`, or the server's environment) an account has **one
session at a time**, in every workspace and on the console together:

- Signing in signs the account out everywhere else: another device, another browser, another
  workspace, the console. Each of those sessions ends at its next request, and its "keep me signed
  in" cookie stops working.
- When another session may still be in use, the right password is not enough: the login page asks,
  in a dialog, **Sign out your other sessions?** **Sign in here** goes on (within two minutes, without
  typing the password again); **Cancel** leaves the other session as it was. A wrong password fails
  as usual, and never tells whether the account is signed in elsewhere.
- Whether another session [may still be in use](#sessions) is the registry's: signing out ends a
  session at once, and the next sign-in asks nothing.
- The sign-ins of the application itself (an invitation accepted, a password changed) sign the
  other sessions out without asking. A "keep me signed in" cookie signing its session in again
  signs no one out.

Two sign-ins at the same moment both succeed, and the later one wins at the next request.
Turning the setting on signs no one out; the first sign-in after it does.

## API keys

A system outside the workspace calls its [REST API](api.md) with an API key. The key acts as one
role: the role's permissions decide what it may do, restricted fields included, exactly as for a
member who holds only that role. Whoever makes a key gives only a role they could grant here. The
key stops working when its maker no longer can (a role or a permission taken away, the maker
removed from the workspace or deactivated), and when its role is deleted or renamed. See
[A key follows its maker's rights](api.md#a-key-follows-its-makers-rights).

A member holding `api.tokens` may also make **personal tokens**, acting as themselves, read only or
read and write, always expiring; their messages only if chosen. See [Personal tokens](api.md#personal-tokens--accountapi-tokens).
With the same permission they may allow **applications**, such as an assistant, to act for them
(OAuth 2), within the same limits. See [Applications](api.md#applications-oauth-2--adminapi-apps).
The [MCP server](mcp.md) takes the same three bearers, with the same rights.

## Not yet available

- [Passkeys](#passkeys) on a workspace's own domain, and for a portal's users.
- Managing users beyond the members of a workspace from the admin UI (console only).
- Conditions in a package's roles: an exported role gives the action, without its conditions.
- Sharing records: the Share permission and its conditions can be set on a role's grid, and do
  nothing yet. `created_by`, for "the records I created", isn't written yet either.
