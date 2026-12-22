# The portal

A workspace is a back office: its **members** sign in to it and work on its records. The
**portal** lets the people the workspace models as records sign in too, each with their own
access: the customers of a `customer` object, the employees of an `employee` object. They sign in
on the workspace's own host, at `/portal`, and never reach the back office.

> **What is there today.** Portal objects, the access of their records (given from the back
> office, by invitation), the portal's sign-in, "Forgot your password?", and an identity following
> its record. What a portal user may then see and do (their roles, `$MY_RECORD` in the
> conditions), the applications signing them in through OAuth 2 and OpenID Connect, and
> self-registration come next: see [the plan](internal/portal-plan.md).

## Portal users are not members

A portal user is never a member, and a member never signs in to the portal as such:

- **An identity of the workspace.** A member's account is one email for the whole installation
  ([Users and workspaces](access.md#users-and-workspaces)). A portal identity belongs to one
  workspace only: the same address may sign in to the portals of two workspaces, as two
  identities with their own passwords, and to the back office as a member, with a third.
- **A firewall of its own.** The portal's sign-in loads portal identities only, and the back
  office's loads members only. A portal user's session opens nothing of the back office (`/`
  sends them to `/login`), and a member's opens nothing of the portal.
- **Never a member's rights.** A portal user's id, the one roles are given to, is
  `portal:<id>`, never their email: a member with the same address lends them nothing.

## The model: a record and its identity

Each portal user is **one record** of a portal object, the person (their name, their data,
managed like any record), and **one identity**, their credentials: an email, a password, whether
the address is verified, the last sign-in. The identity is no field of the record: its password
never reaches a grid, an export, the API or the history.

The identity takes its address from the record's **email field**, chosen in the object's portal
settings, and follows it (see [An identity follows its record](#an-identity-follows-its-record)).

| Status | What it means |
|---|---|
| **No access** | The record has no identity |
| **Invited** | Access given, the invitation mailed; the password is not chosen yet |
| **Active** | Signs in to the portal |
| **Deactivated** | May not sign in, nor follow an invitation, until activated again; the password is kept |

## Making an object a portal object — `/admin/objects/<object>/portal`

The **Portal** page of an object's admin pages (permission `admin.portal`): choose its **email
field**, one of its fields of the `email` type, then **Let its records sign in**. Changing the
email field later is the same form.

**Turn off** stops its records signing in. It's refused while any of them has access: remove
their access first.

From the console:

```bash
symfony console portal:object:enable customer email --workspace=acme
symfony console portal:object:disable customer --workspace=acme
```

## Giving and taking access

On the page of a portal object's record, the **Portal access** card (permission `admin.portal`,
and the right to read that record and its email field):

| Action | What it does |
|---|---|
| **Give access** | Makes the record's identity from its email and mails an invitation: a link to choose a password, working once, for 7 days. Refused when the record has no valid email, or when another record already signs in with it |
| **Resend the invitation** | A new link, the old one stops working (an invited identity) |
| **Send a password reset** | A link to choose a new password, working once, for an hour (an active identity) |
| **Deactivate** / **Activate** | It may no longer sign in, or may again; a session open is signed out at its next request |
| **Remove access** | Deletes the identity; access can be given again later, as a new invitation |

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
symfony console portal:identity:list --object=customer --workspace=acme
symfony console portal:identity:deactivate mario@example.com --workspace=acme  # --activate to undo
```

## Signing in — `/portal/login`

The portal's pages are on the workspace's host (`https://acme.example.com/portal/login`), in the
workspace's branding, light and dark, with none of the back office's navigation:

- `/portal/login` signs in with the email and the password. Five tries a minute per address and
  email. An unknown, invited and deactivated address all get the same error.
- `/portal` is the page a portal user lands on. For now it says who is signed in; the frontends
  that use the portal come with the next phases.
- `/portal/logout` signs out.
- `/portal/password/forgot` mails a link to choose a new password, to an active identity. The
  answer is the same whether the address has access or not, and the requests are limited per
  address and per IP (three every quarter of an hour).
- `/portal/link/<token>` is where every mailed link leads: an invitation's and a reset's ask for
  a password (12 characters at least), a verification's asks to confirm the address. Choosing a
  password through a link also verifies the address it was mailed to.

The portal has no "keep me signed in" and no second factor yet.

## An identity follows its record

- **The record deleted**: its identity goes, and with it the access.
- **The record's email changed**: the identity's address changes too, unverified until the link
  mailed to the new address is followed (an invited identity gets its invitation again there
  instead). It may still sign in meanwhile, with the new address. Moving the address moves the
  sign-in, so a member changes it only holding `admin.portal`: one who may edit the record but
  not its portal access is refused (a change of case only is not a move). A command, or a
  workflow run with no one signed in, may change it.
- **A change that would break it is refused**: emptying the email of a record that has access, or
  giving it the address another identity signs in with. Remove the access first.
- **The object renamed** carries its identities along; **the object purged** deletes them; **the
  email field renamed** stays the email field; **the email field purged** leaves the identities
  signing in with the address they had, and no access can be given until another email field is
  chosen.

Writes that dispatch no events (a package's seeds, a workflow run told not to) are not followed.

## Under the hood

The portal's tables live in the workspace's data schema, next to its roles: `portal_object` (the
portal objects and their email fields), `portal_identity` (one row per identity, its password as
a hash, unique per email and per record) and `portal_password_link` (the links mailed, kept as the
SHA-256 of their token). They go with the workspace when it's deleted or [reset](workspaces.md#resetting-a-workspace),
and they're never offered as [tables to make objects of](database-tables.md).
