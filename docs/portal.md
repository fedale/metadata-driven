# The portal

A workspace is a back office: its **members** sign in to it and work on its records. The
**portal** lets the people the workspace models as records sign in too, each with their own
access: the customers of a `customer` object, the employees of an `employee` object. Each portal
object is **a portal of its own**, on the workspace's own host: the customers sign in at
`/portal/customer/login`, the employees at `/portal/employee/login`, and neither reaches the back
office.

> **What is there today.** Portal objects and the fields their people sign in with, the access of
> their records (given from the back office, by invitation or with a password the admin types, or
> taken by the people themselves through a [sign-up](#signing-up--portalobjectregister)), each
> portal's sign-in, "Forgot your password?", the change of a password an admin gave, an identity
> following its record, what a portal user may read and write (their
> [portal roles](#portal-roles) and `$MY_RECORD.<object>` in the conditions), and the
> [applications](api.md#portal-applications) that sign them in through OAuth 2 and call the API
> for them, and sign them in with [OpenID Connect](api.md#openid-connect). The portals wear the
> workspace's [branding](settings.md#branding). To build the frontend itself, follow
> [the recipes](portal-recipes.md): a Symfony application, a SPA, a mobile app.

## Portal users are not members

A portal user is never a member, and a member never signs in to the portal as such:

- **An identity of the workspace.** A member's account is one email for the whole installation
  ([Users and workspaces](access.md#users-and-workspaces)). A portal identity belongs to one
  workspace only: the same address may sign in to the portals of two workspaces, as two
  identities with their own passwords, and to the back office as a member, with a third.
- **A firewall of its own.** The portals' sign-in loads portal identities only, and the back
  office's loads members only. A portal user's session opens nothing of the back office (`/`
  sends them to `/login`), and a member's opens nothing of the portals.
- **One portal per portal object.** An identity signs in to its object's portal only: signed in
  to the customers' portal, the employees' pages ask to sign in. An email is unique within a
  portal object, so the same person may be a customer and an employee, with two identities and
  two passwords. A browser holds one portal session at a time: signing in to a second portal
  signs out of the first (its sign-in page says so).
- **Never a member's rights.** A portal user's id, the one roles are given to, is
  `portal:<id>`, never their email: a member with the same address lends them nothing.

## The model: a record and its identity

Each portal user is **one record** of a portal object, the person (their name, their data,
managed like any record), and **one identity**, their credentials: an email, a password, whether
the address is verified, the last sign-in. The identity is no field of the record: its password
never reaches a grid, an export, the API or the history.

The identity takes its address from the record's **email field**, chosen in the object's portal
settings, and follows it (see [An identity follows its record](#an-identity-follows-its-record)).
The address is always needed: the invitations, resets and verifications go to it. The person may
sign in with other fields of their record (see [Login fields](#login-fields)).

| Status | What it means |
|---|---|
| **No access** | The record has no identity |
| **Invited** | Access given, the invitation mailed; the password is not chosen yet |
| **Active** | Signs in to the portal; with a password an admin gave, changes it first |
| **Deactivated** | May not sign in, nor follow an invitation, until activated again; the password is kept |

## Making an object a portal object — `/admin/objects/<object>/portal`

The **Portal** page of an object's admin pages (permission `admin.portal`): choose its **email
field**, one of its fields of the `email` type, the fields its people **sign in with**, then
**Let its records sign in**. The page then shows the portal's address. Changing either later is
the same form.

An object named `login` or `link` can't be a portal object: its portal's address would be one of
the portal's own pages. Rename it first.

### Login fields

What a person types on their portal's sign-in, next to the password:

- **The email field**, by default (nothing ticked), matched ignoring case.
- **Unique fields** of the object, of the `text`, `email`, `tel` or `number` type: a username, a
  phone, a tax code. Matched exactly as stored, spaces around trimmed: a tax code stored in
  capitals is typed in capitals.

With several ticked, the sign-in box is labelled with them all ("Username, Tax code or Email")
and the value is looked up in each. A value that names two different records (one record's
username is another's tax code) signs no one in, with the usual error: whom it meant isn't
guessed. A login field renamed follows; one deleted leaves the list; one of them can't be
made non-unique while it's chosen (a value would no longer name one record).

**Turn off** stops its records signing in. It's refused while any of them has access: remove
their access first.

From the console:

```bash
symfony console portal:object:enable customer email --workspace=acme
symfony console portal:object:enable customer email --login-field=username --login-field=email --workspace=acme
symfony console portal:object:disable customer --workspace=acme
```

## Giving and taking access

On the page of a portal object's record, the **Portal access** card (permission `admin.portal`,
and the right to read that record and its email field):

| Action | What it does |
|---|---|
| **Give access** | Makes the record's identity from its email, either way: **an invitation** mailed, a link to choose a password, working once, for 7 days; or **a password you type** (**Generate** fills 20 random characters, **Copy** puts them on the clipboard): active at once, no mail sent, the person changes it at their first sign-in. Refused when the record has no valid email, or when another record of the object already has it |
| **Set a password** | A password you type for an access already given (an invited one becomes active): changed at the next sign-in; its open sessions end |
| **Resend the invitation** | A new link, the old one stops working (an invited identity) |
| **Send a password reset** | A link to choose a new password, working once, for an hour (an active identity) |
| **Deactivate** / **Activate** | It may no longer sign in, or may again; a session open is signed out at its next request |
| **Remove access** | Deletes the identity; access can be given again later |

A password you type is never mailed, logged nor shown again: hand it over yourself. Until the
person changes it, every portal page sends them to the change of password.

The card also shows the identity's address, whether it's verified, whether the invitation is
pending or expired, and the last sign-in.

The card and its actions follow the member's [read policies](access.md): a record their role
can't read, or whose email field is hidden from them, has no card, and its card's address answers
404, as the record's page does.

The object's grid gets a **Portal access** column (No access, Invited, Active, Deactivated), for
whoever holds `admin.portal`. It's read from the identities, not stored on the record, so it
can't be filtered or sorted. On the grid of a [view](views.md), it starts hidden: the **Columns**
menu shows it.

From the console:

```bash
symfony console portal:identity:invite customer 0193f1d6-… --workspace=acme   # or resend it
symfony console portal:identity:invite customer 0193f1d6-… --password --workspace=acme  # asked hidden
symfony console portal:identity:list --object=customer --workspace=acme
symfony console portal:identity:deactivate customer mario@example.com --workspace=acme  # --activate to undo
```

### How many

The workspace's [plan](workspaces.md#plans) may limit its portal users (`portal_users`), every
portal object's together, whatever their status. Once reached, giving access is refused, and the
sign-up closes; removing an access frees a place. The Portal page shows how many there are
against the limit.

## Portal roles

What a portal user may read and write is given by **portal roles**, never by a member's role. A
role is made for one audience, once and for all: the members, or the portals.

- **Apart on the roles page.** [`/admin/roles`](access.md#the-roles-page--adminroles) lists the
  portal roles under the members' roles, with their own **Add portal role** button. A portal role
  is edited the same way, with conditions and field restrictions.
- **Records and fields only.** A portal role is offered the objects' and the fields' permissions
  only: never an `admin.*` permission, `api.tokens`, `assistant.use`, `dashboards.personal` nor a workflow's. A portal
  role includes portal roles only, and a member's role never includes one.
- **Given to portal users only.** A member can't hold a portal role, and a portal user can't hold
  a member's role. A [package](packages.md) makes members' roles only.

Give them from two places:

- **The default role**, on the object's portal settings: given to each record as its access is
  given. Records given access already keep the roles they have. A role renamed follows; deleted,
  the object has no default role any longer.
- **The Portal access card** of a record with access: tick its portal roles, **Save roles**.

Both offer the roles you could give a member (you hold the role, or every permission it gives),
as the members page does. A role you couldn't give stays as it is, ticked or not. Removing a
record's access takes its roles too.

`admin.portal` alone is no way to records: whoever knows a portal user's password reads what
their roles give. So you can't give access to a record whose object's default role you couldn't
grant, set a password for an access holding such a role, or change the email or a login field of
its record (the sign-in would move to an address of yours). Ask someone who could grant those
roles. The console isn't limited: whoever runs it decided.

### `$MY_RECORD.<object>` — what is theirs

A portal role usually gives a person **their own** records only: a customer reads their orders,
not everybody's. Its [conditions](access.md#conditional-permissions) name the record the person
signed in is through **`$MY_RECORD.<object>`**, one variable per portal object:

| Rule on `order`, read | What a customer reads |
|---|---|
| `customer = $MY_RECORD.customer` | The orders whose `customer` relation is them |
| *(no condition)* | Every order |

On the portal object itself, a condition on `id = $MY_RECORD.customer` gives a customer their own
record. The variable has a value for a person signed in to **that** object's portal only: for a
member, an API key, or an employee signed in to the employees' portal, `$MY_RECORD.customer` has
none, and the condition fails, so they read nothing through it. Why one variable per object and not
one `$MY_RECORD`: record ids are unique within an object only, so an employee whose id is also a
customer's would otherwise read that customer's orders.

A portal object renamed renames its variable too: every role's conditions, validations and presets
naming `$MY_RECORD.<old name>` name `$MY_RECORD.<new name>` from the same change.

### In the history

A change a portal user makes is shown in [the history](history.md) by their record: "Mario Rossi ·
Customer portal". To whoever may not read that record: "A Customer portal user". An access removed
since: "A portal user, removed".

## Signing in — `/portal/<object>/login`

Each portal's pages are on the workspace's host (`https://acme.example.com/portal/customer/login`),
in the workspace's branding, light and dark, with none of the back office's navigation:

- `/portal/<object>/login` signs in with a [login field](#login-fields) and the password. Five
  tries a minute per portal and value, and per IP. An unknown value, an invited or deactivated
  identity and a value naming two records all get the same error.
- `/portal/<object>` is the page a portal user lands on. For now it says who is signed in, with
  **Change your password**; the frontends that use the portal come with the next phases.
- `/portal/<object>/password/change` changes the password, after the current one: five tries a
  quarter of an hour per identity, as for members. Signed in with a password an admin gave, every
  portal page sends here first.
- `/portal/<object>/logout` signs out, back to the portal's sign-in.
- `/portal/<object>/register` is the [sign-up](#signing-up--portalobjectregister), when the portal
  object has one, and `/portal/<object>/register/<token>` the page its mailed link opens.
- `/portal/<object>/password/forgot` mails a link to choose a new password, to an active identity
  of that portal. The answer is the same whether the address has access or not, and the requests
  are limited per address and per IP (three every quarter of an hour).
- `/portal` and `/portal/login` lead to the only portal's sign-in, or list the portals (their
  names only) when there are several.
- `/portal/link/<token>` is where every mailed link leads: an invitation's and a reset's ask for
  a password (12 characters at least), a verification's asks to confirm the address. Choosing a
  password through a link also verifies the address it was mailed to, and replaces a password an
  admin gave. The page then leads to the identity's portal.

The portal has no "keep me signed in" and no second factor yet.

## Signing up — `/portal/<object>/register`

A portal object may let people sign up by themselves: the customers of a shop, the applicants of
a call. It's off until you choose its **sign-up form**, under **Sign-up** in the object's portal
settings (`/admin/objects/<object>/portal`, `admin.portal`):

- **Sign-up form**: one of the workspace's [forms](forms.md) rooted at the object. Its fields are
  what a stranger fills, its sections included (their phones, their addresses). The form must ask
  for the object's email field, the address of the identity, and may hold no field a stranger
  can't fill on their own: a relation or a many-to-many would pick among records they may not
  see, a file would let anyone upload, and a password field would wait unhashed until the address
  is confirmed. **None** closes the sign-up.
- **Role given**: the portal role each new identity is given, separate from the
  [default role](#portal-roles) of the accesses the back office gives: strangers often get less.
- **Email domains**: one per line (`acme.com`). When there are some, only their addresses sign up
  (exactly: `acme.com` takes `mario@acme.com`, not `mario@mail.acme.com`). Empty, any address does.

The form is saved **with no record permission checked**: no one is signed in yet, and the form is
what the workspace lets strangers fill. So only a member who could create the records of every
object of the form opens the sign-up with it, and only one who could grant its role opens it or
changes who gets the role (its form, its domains, the role itself); anyone with `admin.portal` may
close it. A form changed afterwards so that it no longer fits closes the sign-up until it's fixed (the
settings page says so).

How it goes:

1. The portal's sign-in page shows **Sign up** when the sign-up is open. The page is the form's,
   in the portal's layout, in the visitor's language.
2. Submitting it checks everything as the form would be saved (its required fields, its unique
   values, its sections' rows), then mails a link to the address. **Nothing is made yet**: the data
   waits for a day.
3. The link's page asks for the **password**, twice: it's chosen there, by whoever holds the
   mailbox, never by whoever typed the address on the sign-up (someone else, possibly). Submitting
   it (a mail scanner opening the link makes nothing) saves the form, the record and its sections,
   and makes the identity, active and verified, with that password and the role given, in one
   transaction; the person is signed in. If they signed up on the way of an
   [application's authorization](api.md#portal-applications), they're back on it, in the same
   browser.

So an address never confirmed leaves no record behind, takes no unique value (a username) and
runs no workflow: the record's `created` [workflows](workflows.md) run when the address is
confirmed, as for any record created. A link not followed in a day expires, and
[`portal:gc`](console.md#portalgc) deletes what it held; signing up again sends a new link and
replaces the one waiting. If, meanwhile, the form changed or a value was taken, confirming says so
and asks to sign up again.

The page answers the same whether the address is new or not, after the same checks of the form
(but the uniqueness of the email field). An address the portal knows already (an identity of the
portal has it, or a record holds it in a unique email field) gets a mail saying so, with the way to
"Forgot your password?", instead of a link; nothing else happens. The
sign-ups are limited per address (three every quarter of an hour) and per IP (ten an hour), each
sending a mail. There is no captcha.

## An identity follows its record

- **The record deleted**: its identity goes, and with it the access. A record [brought
  back](history.md#bringing-a-deleted-record-back) has none: invite it again.
- **The record's email changed**: the identity's address changes too, unverified until the link
  mailed to the new address is followed (an invited identity gets its invitation again there
  instead). It may still sign in meanwhile, with the new address. Moving the address moves the
  sign-in, so a member changes it only holding `admin.portal`: one who may edit the record but
  not its portal access is refused (a change of case only is not a move). A command, or a
  workflow run with no one signed in, may change it.
- **A login field changed** (a username, a tax code) takes `admin.portal` too: it's what the
  person signs in with, and a value set equal to another record's would leave them unable to sign
  in.
- **A change that would break it is refused**: emptying the email of a record that has access, or
  giving it the address another identity of the object has. Remove the access first.
- **The object renamed** carries its identities along, and its portal moves to the new name;
  **the object purged** deletes them; **the email field renamed** stays the email field; **the
  email field purged** leaves the identities with the address they had, and no access can be
  given until another email field is chosen.

Writes that dispatch no events (a package's seeds, a workflow run told not to) are not followed.

## Under the hood

The portal's tables live in the workspace's data schema, next to its roles: `portal_object` (the
portal objects, their email fields and default roles), `portal_login_field` (their login fields, in order),
`portal_identity` (one row per identity, its password as a hash, unique per object and email and
per record, with whether an admin gave the password), `portal_password_link` (the links mailed, kept as the
SHA-256 of their token) and `portal_signup` (the sign-ups waiting for their address to be confirmed:
the form's data as posted and the SHA-256 of the link's token, until it expires; no password).
`portal_object` also holds each object's sign-up: its form, its role, its email domains. They go with the workspace when it's deleted or [reset](workspaces.md#resetting-a-workspace),
and they're never offered as [tables to make objects of](database-tables.md). Which roles are
portal roles is `auth_role_audience` (one row per portal role; a role with no row is a members'),
next to the RBAC tables.
