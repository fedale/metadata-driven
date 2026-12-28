# The REST API

A system outside the workspace (a shop, a script, a BI tool) calls the workspace over HTTP with an
**API key**. Each key acts as one of the workspace's roles. It reads and writes what that role
gives: the same objects, the same restricted fields and the same refusals as a member who holds
only that role.

The API lives under `/api/v1/`, on the workspace's own host (`https://acme.example.com/api/v1/…`).
A key opens its own workspace only.

A member may also call it with a **personal token**, acting as themselves: see
[Personal tokens](#personal-tokens--accountapi-tokens). Or they may allow an **application**, such
as an assistant like claude.ai, to call it for them through OAuth 2: see
[Applications (OAuth 2)](#applications-oauth-2--adminapi-apps).

> **What is there today.** The keys, the personal tokens and the applications (OAuth 2); the
> model; the records, read (list, filter, search, page, one record, its history, its files) and
> written (create, change, delete, a status's transition, files sent along); the [messages](#messages)
> between members; the API described as
> OpenAPI 3.1. An MCP server for the assistants is planned, see [the plan](internal/mcp-plan.md).

## API keys — `/admin/api-keys`

**API**, in the admin's sidebar, opens to two pages: **API keys** (this one) and **Applications**. You need the `admin.api` permission to see them.
Each row shows:

- the key's name and the role it acts as;
- the start of the key (`md_3f9a0c12b4e7_…`);
- who made it and when;
- when it expires and when it was last used, and from which address;
- whether it is active, expired or revoked.

**New key** asks for three things:

- **Name**: what the key is for, e.g. "Shop sync".
- **Role**: the list holds only the roles you could grant on the members page, which means you hold
  every permission of the role. A key never has more rights than its maker.
- **Expires**: never, or in 30 days, 90 days or a year.

The key appears once, right after you make it, with a **Copy** button. Copy it then: the application keeps only its hash
and can never show it again. If the key is lost, revoke it and make another.

**Revoke** stops a key at once, and the request that uses it next is refused. A revoked key stays
listed, for its history.

### A key follows its maker's rights

On every request, the application checks again that whoever made the key can still give its role.
The key stops working when its maker:

- loses the role, or one of the permissions it gives, or holds one with
  [conditions](access.md#conditional-permissions) only (unless they hold the role itself);
- is removed from the workspace (even though a member removed keeps their roles, unused);
- has their account deactivated;
- has their account deleted: the key is then revoked, in every workspace, and stays revoked if the
  address signs up again.

The key also stops working when its role is deleted or renamed. Make a new key in that case. A
workflow's `act_as` step follows the same rule (see
[Workflows](workflows.md#permissions)).

A key made on the command line (`api:key:create`, below) has no maker. It belongs to the
installation's operator, acts as any role of the workspace, and keeps working as long as the role
exists.

## Personal tokens — `/account/api-tokens`

A member's own token, for their own scripts: a spreadsheet refreshed, a report sent each month. It
calls the API **as the member**: their roles, their restricted fields, their name in the
[history](history.md) ("by the API, token Monthly report", with the member as author). A workflow
started by its write runs for the member, as if they had written from a page.

You need the `api.tokens` permission, given to roles on the roles page. With it, **API tokens**
appears in your account's menu and opens your tokens' page. **New token** asks for:

- **Name**: what it is for.
- **Access**: **Read only** (the default; any request but a `GET` is refused with a 403) or **Read
  and write** (whatever you may write).
- **Messages too**: whether it opens your [messages](#messages), within its access. Off unless you tick it, and
  offered only if you hold `messages.use`. It can't be changed later: make another token.
- **Expires**: in 30 days, 90 days (the default) or a year. A personal token always expires.

The token starts with `mdp_` (a key with `md_`) and appears once, with a **Copy** button. Its page
lists your tokens, with their last use, and **Revoke** stops one at once. Nobody else sees your
tokens there; the admins see them all, with their owner, on the keys page, and may revoke them.

A token stops working when its member loses `api.tokens`, leaves the workspace or has their account
deactivated. Deleting the account deletes its tokens, in every workspace: an address signing up
again never gets the old ones back. A change of the account's email moves them to the new
address. Resetting the password through a link revokes them, in every
workspace: a reset is how an account is taken back, and whoever held it may have made one. A
password changed after the current one keeps them. It reads and writes no more than they may at the time of each
request: a role taken away is taken from the token too.

Use a workspace key for a system of the workspace (a shop, a sync): it acts as a role, not as a
person, though it still depends on its maker's rights ([A key follows its maker's
rights](#a-key-follows-its-makers-rights)). For a system that must outlive whoever set it up, make
the key on the command line.

## Applications (OAuth 2) — `/admin/api-apps`

A member may allow an **application** to act for them: an assistant such as claude.ai or Claude
Code, or any client of OAuth 2. The application never sees the member's password. The member signs
in to the workspace, sees what the application asks, and allows it or not. The application then
calls the API **as the member**, as a personal token does: their roles, their restricted fields,
their name in the [history](history.md) ("by the application Claude", with the member as author).

**Applications are off** until an admin turns them on, per workspace: **Applications**, under
**API** in the admin's sidebar (`/admin/api-apps`, permission `admin.api`). Turned off, no member may allow one, the
endpoints below answer 404, and every token already given stops working (they work again once the
applications are back on, until they expire).

### Connecting an assistant

Give the assistant the API's address, `https://acme.example.com/api`, or the
[MCP server's](mcp.md), `https://acme.example.com/mcp` (the metadata of that resource is
`/.well-known/oauth-protected-resource/mcp`). The assistant does the rest:

1. It calls the API without a token. The 401 answer names the metadata of the resource
   (`WWW-Authenticate: Bearer resource_metadata="https://acme.example.com/.well-known/oauth-protected-resource/api", scope="records:read records:write model:write"`).
2. It reads them, then the authorization server's
   (`/.well-known/oauth-authorization-server`): the workspace is its own authorization server, its
   origin the issuer.
3. It makes itself known (below), then sends the member to `/oauth/authorize`.
4. The member signs in if they aren't, and sees the application's name, where they'll be sent back,
   and what it asks. A warning says so when no admin registered it. **Allow** sends them back to
   the application with a code; **Don't allow** with an `access_denied` error.
5. The application exchanges the code for an access token (`mdo_…`, an hour) and a refresh token
   (30 days), at `/oauth/token`.

To allow an application, a member needs the `api.tokens` permission, as for a personal token.

### How an application makes itself known

- **By the address of its metadata** (Client ID Metadata Documents, what the MCP specification
  recommends): its `client_id` is an `https` address serving a JSON document with its name and its
  redirect URIs. The workspace reads it when a member opens the authorization page (5 seconds, 64 KB
  at most, never an address of a private network), and again after a day. The application must be
  able to sign in as a public client, with PKCE: its `token_endpoint_auth_method` is `none`, or
  `none` is among its `token_endpoint_auth_methods_supported` (ChatGPT's document declares
  `private_key_jwt` and lists `none` there). The workspace offers no `private_key_jwt`.
- **By registering itself** (RFC 7591): `POST /oauth/register` with its `redirect_uris`, `client_name`
  and `token_endpoint_auth_method` (`none` for a public client, the usual case). Ten registrations an
  hour per address.
- **Registered by an admin**: **Register an application** on the applications page, with its name,
  its redirect URIs (one per line) and, for an application running on a server, **With a secret**.
  The `client_id` and the secret appear once. The members see no warning for it.

A redirect URI is an `https` address, or an `http` one on `localhost`, `127.0.0.1` or `[::1]`
(an application on the member's own computer, such as Claude Code), whose port is not compared.
None may hold a fragment, user info (`user@`), a backslash, white space or a control character:
a browser could read its host otherwise than the workspace does.

### What the workspace checks

- **PKCE with S256** on every authorization, whatever the application; `plain` is refused.
- The redirect URI must be one of the application's, exactly (but the port of a loopback one).
  Otherwise the page shows the error and sends no one anywhere.
- An application's `resource`, when it sends one (RFC 8707), must be the workspace's origin or
  `/api` on it: a token is good for this workspace only.
- The authorization response carries `iss`, the issuer (RFC 9207).
- A code works once, for five minutes. A refresh token works once: each refresh gives a new one
  and revokes the old one, with its access token.
- On every request, as for a personal token: the member is still an active member holding
  `api.tokens`, the application not revoked, the token neither expired nor revoked. A refresh is
  refused too when the member may no longer allow applications.

### Scopes

| Scope | What the application may do |
|---|---|
| `records:read` | Read the records the member may read (the default) |
| `records:write` | Create, change and delete the records the member may (implies `records:read`) |
| `model:write` | Build the workspace's model through the [MCP server](mcp.md#building-the-model): draft, preview and install packages, and [change it in place](mcp.md#changing-the-model-in-place) (objects, fields, forms, views, navigation), if the member holds `admin.metadata`; the roles' record permissions, if they hold `admin.roles` (implies `records:read`) |
| `messages:read` | Read the member's [messages](#messages), if they hold `messages.use`. Not the records |
| `messages:write` | Read them, and write as the member (implies `messages:read`). Not the records |

The scopes of [OpenID Connect](#openid-connect), `openid`, `profile` and `email`, tell the
application who signed in.

Without `records:write`, any request but a `GET` is a 403 whose `WWW-Authenticate` names the
missing scope (`error="insufficient_scope", scope="records:write"`).

The messages have scopes of their own: an application given the records doesn't open them, and one
given them alone reads no record, nor the names of the records, views or dashboards a message
names. They are listed in the metadata, but the 401 answered to a request without a token does not suggest
them, since assistants ask for every scope suggested: an application asks for them by name.

### Taking the permission back

- The member: **Applications you allowed**, on their **API tokens** page, lists the applications
  acting for them, with what they may do. **Revoke** stops one at once; it must ask again.
- The application itself: `POST /oauth/revoke` (RFC 7009) with the token, an access or a refresh
  token.
- An admin: **Revoke** on the applications page stops the application for every member. A
  revoked application stays revoked, even one known by the address of its metadata: `oauth:gc`
  never deletes it, so it is never known again.
- Deleting an account deletes what it allowed, in every workspace, and so does a new password
  (changed, or reset through a link): a reset is how an account is taken back, so the member
  allows their applications again. A reset through a link also revokes their personal tokens,
  in every workspace (still listed on their account page, revoked): whoever held the account may
  have made one. A password changed after the current one keeps them.

The expired codes and tokens, and the applications that came by themselves and went unused for 30
days (`app.oauth.unused_client_days`), are deleted by [`oauth:gc`](console.md#oauthgc).

### Portal applications

An application can be registered for a [portal](portal.md) instead of the members: the frontend
of your customers, of your employees. Its people sign in through **their portal** and allow it;
no member ever does.

- **Registering one.** On the applications page, **For**: a portal object instead of **The
  members**. It needs `admin.portal` on top of `admin.api`, and the object made a portal object
  first ([its **Portal** page](portal.md#making-an-object-a-portal-object--adminobjectsobjectportal)):
  until then **For** offers the members only, and says why under the field. **The workspace's own** (a portal's
  application only, registered by a super admin) skips the consent page: its people sign in, and
  it's allowed at once. Tick it for your own frontend, never someone else's: it acts with every
  portal role its people hold, so only someone who could grant them all may register it. Applications that register themselves, or are known
  by their metadata's address, are always the members'.
- **Signing in.** The application sends its user to the usual `GET /oauth/authorize`, which sends
  the request on to `/portal/<object>/oauth/authorize`: the portal's sign-in, then its consent
  page in the portal's look. The password never reaches the application. When the portal object
  takes [sign-ups](portal.md#signing-up--portalobjectregister), the sign-in page offers **Sign
  up**: once the new user confirms their address in the same browser, they're back on the
  authorization.
- **What it may do.** Its tokens act as the portal user: their [portal roles](portal.md#portal-roles)
  (records and fields only) and `$MY_RECORD.<object>` in the conditions. `model:write` and
  the messages' scopes are never given, and the MCP server refuses its tokens: a portal application calls the REST API.
- **Only some of its people.** **Only for the portal roles**, when registering it, or **Who may
  use it** on its row later: tick roles, and only the people holding one of them allow it and
  use it; none ticked when registering it, every person of its portal. Later, opening it to
  everyone again takes ticking **Every person of its portal**: unticking every role is refused,
  so a slip never opens it. It's checked when they allow it, at every refresh and on every
  request, so taking the last of those roles from someone stops their tokens at once. A role
  renamed is followed; a role deleted stays listed, held by no one (the row warns), whatever is
  saved after. Changing it needs `admin.portal`, and for the workspace's own application a super
  admin, as registering it.
- **Who allows what.** A member never allows a portal's application, a portal user never a
  members' one, and one portal's people never another portal's: refused when allowing, at every
  refresh and on every request.
- **Taking it back.** The person: **Applications**, on their portal, lists what they allowed and
  takes it back. Deactivating or removing their access, deleting their record, or a new password
  (set by an admin, changed, or reset through a link) deletes their tokens at once: they allow
  their applications again.

### OpenID Connect

An application that wants to **sign its user in**, not only call the API, speaks OpenID Connect:
another web application, a SPA with an OIDC library. It works for the members' applications and
the portals' alike, on top of the flow above: the same authorization endpoint, the same code with
PKCE, the same token endpoint.

**It's on** when the applications are, and the installation has a signing key
(`OIDC_SIGNING_KEY`, see [Deploying](deployment.md#openid-connect)). Without one, the scopes below
are refused and the endpoints below answer 404.

| Scope | What the application learns |
|---|---|
| `openid` | Who signed in: an **ID token** comes with the first access token, and `/oauth/userinfo` answers |
| `profile` | Their name |
| `email` | Their email address, and whether it was verified |

A token of these scopes alone signs its user in and calls no API: `records:read` is implied by
the API's scopes only, and the API refuses a token that holds none (401). Ask `openid
records:read` to do both.

**The ID token** is a JWT signed with RS256, checked against `/oauth/jwks`. It's good for five
minutes, comes only with the exchange of a code (never with a refresh), and holds:

| Claim | Value |
|---|---|
| `iss` | The workspace's address, `https://<workspace host>` |
| `sub` | Stable, never the email: a member's user id, a portal user's identity id |
| `aud`, `azp` | The application's `client_id` |
| `iat`, `exp` | When it was issued, and when it expires |
| `nonce` | The `nonce` of the authorization request, when it sent one (255 characters at most) |
| `auth_time` | A portal user's last sign-in to their portal; a member's isn't given |
| `name`, `given_name`, `family_name` | With `profile`. A member's first and last name; a portal user's `name` is their record's label |
| `email`, `email_verified` | With `email`. A portal user's address is verified once they followed a link mailed to it. A member's is verified once they followed a password reset's link, which goes to the address alone. Their invitation and welcome links don't count: the admin who made them is shown them too |

`/oauth/userinfo` answers the same claims of the person's (`sub` and those of the scopes), for an
access token granted `openid`, sent as `Authorization: Bearer mdo_…`.

**Signing out** from the application (RP-Initiated Logout): it sends its user to
`/oauth/logout` with `id_token_hint` (an ID token it got, expired or not), and optionally
`post_logout_redirect_uri` (exactly one of its redirect URIs) and `state`. A portal's application
is sent on to `/portal/<object>/oauth/logout`. The person is signed out only when the ID token is
theirs: an application never signs anyone else out. Then they're sent to the address given, with
`state`, or to the sign-in page.

Not supported: the implicit and hybrid flows (`response_type` is `code` only), `prompt`, `max_age`,
`acr_values`, requesting claims one by one, and pairwise subjects.

### The endpoints

| Address | What |
|---|---|
| `GET /.well-known/oauth-protected-resource/api` | The API's metadata (RFC 9728) |
| `GET /.well-known/oauth-authorization-server` | The authorization server's metadata (RFC 8414) |
| `GET /oauth/authorize` | The member's authorization page (signed in); a portal's application is sent on to `/portal/<object>/oauth/authorize` |
| `POST /oauth/token` | A code or a refresh token for an access token, `application/x-www-form-urlencoded`; 60 requests a minute per address |
| `POST /oauth/register` | An application registering itself (JSON) |
| `POST /oauth/revoke` | Token revocation |
| `GET /.well-known/openid-configuration` | [OpenID Connect](#openid-connect)'s discovery document |
| `GET /oauth/jwks` | The public keys of the ID tokens (JWK Set) |
| `GET`, `POST /oauth/userinfo` | The claims of the person an access token acts for |
| `GET`, `POST /oauth/logout` | Signing out from the application; a portal's application is sent on to `/portal/<object>/oauth/logout` |

## Calling the API

Send the key in the `Authorization` header, as a bearer token, on every request:

```
curl https://acme.example.com/api/v1/me \
  -H 'Authorization: Bearer md_3f9a0c12b4e7_Vb2…'
```

The API has no session and no cookie. A browser that is signed in to the workspace is not signed in
to the API.

### `GET /api/v1/me`

Who you are: the key, the role it acts as and the workspace. Call it to check a key. For a
personal token, `role` is null, `member` is your email, and `key.personal`, `key.scope` and
`key.messages` (whether it opens your messages) say what it is. For an application, `app` replaces `key`, with its `id`, `clientId`, `name`, the
`scopes` it was given and when its token expires. For a [portal application](#portal-applications),
`member` is null and `portal` gives the portal object, the identity's `id` and `email`, and their
record's `id` and `href` (read it there, as their portal roles let them).

```json
{
    "key": {
        "id": "0193f1d6-…",
        "name": "Shop sync",
        "prefix": "3f9a0c12b4e7",
        "createdBy": "ada@example.com",
        "createdAt": "2026-12-05T10:12:03+00:00",
        "expiresAt": null,
        "personal": false,
        "scope": "write",
        "messages": false
    },
    "role": "ROLE_SHOP",
    "member": null,
    "workspace": { "slug": "acme", "name": "Acme" }
}
```

## The model

### `GET /api/v1/objects`

The objects whose records the key may read: `{"data": [{"name": "employee", "label": "Employee",
"labelPlural": "Employees", "keyType": "uuid"}, …]}`.

### `GET /api/v1/objects/<object>`

The object and its fields, those the key may read. A field restricted for reading that the role
doesn't give is not listed. A password is listed with `writeOnly: true`, since it is never read.
Each field has:

| Member | Meaning |
|---|---|
| `name`, `label`, `type` | Its machine name (the key of its value), its label, its [type](field-types.md) |
| `required`, `unique` | Its rules |
| `computed` | A formula or a rollup: read, never written |
| `writeOnly` | A password: written, never read |
| `writable` | Whether the key may write it: the role writes records of the object, and the field isn't restricted for writing |
| `target` | The object a relation or a many-to-many field points at |
| `settings` | Its settings, as the admin sets them: a select's `options`, a number's `decimals`, a date's `includeTime`… |

An object the key may not read is a 403, and an unknown one a 404.

## Reading records

When the key's role has conditions on View
([Conditional permissions](access.md#conditional-permissions)), the key reads the records and
fields they allow only: a record out of them is left out of lists and searches, and its `GET` is
a 404, as an unknown one.

### A record

```json
{
    "id": "0193f1d6-…",
    "createdAt": "2026-12-05T10:12:03+00:00",
    "updatedAt": "2026-12-05T10:15:41+00:00",
    "values": {
        "name": "Ada",
        "rate": "12.50",
        "active": true,
        "hired": "2026-03-01",
        "meeting": "2026-03-02T09:30:00+01:00",
        "starts": "08:15",
        "level": "senior",
        "labels": ["math", "poetry"],
        "department": "0193f1d6-…",
        "skills": ["0193f1d7-…"],
        "contract": {"id": "0193…", "name": "contract.pdf", "size": 48213, "type": "application/pdf", "url": "https://acme.example.com/api/v1/files/0193…"}
    }
}
```

The values are written as the [CSV import](import.md) takes them:

| Field | Value |
|---|---|
| Text, email, link, phone, colour, codes | A string |
| Number | An integer; with decimals, a string (`"12.50"`), so that no digit is lost |
| On/off | `true` or `false` |
| Date | `"2026-03-01"`; with a time, ISO 8601 with its offset (`"2026-03-02T09:30:00+01:00"`) |
| Time | `"08:15"`, or `"08:15:30"` when the field keeps seconds |
| Select, status | The option's value (`"senior"`), not its label |
| Tags | A list of strings |
| Relation | The related record's id |
| Many-to-many | The linked records' ids |
| File | `{id, name, size, type, url}`; a list of them when the field takes several |
| Formula, rollup | As the type it returns |

A field the key may not read is missing, and so is a password. A related record shows by its id
only, never by its label.

### `GET /api/v1/objects/<object>/records`

A page of records: `{"data": [<record>, …], "meta": {"total": 120, "next": "<cursor>"}}`. With no
sort, the oldest come first.

| Parameter | Meaning |
|---|---|
| `limit` | Records a page, 1 to 200; 50 by default |
| `after` | The `meta.next` of the page before. `next` is `null` on the last page |
| `sort` | A field to sort on (or `id`), with `-` in front to go down: `sort=-hired`. A record with no value comes last going up, first going down |
| `filter[<field>][<operator>]` | A test on a field. `filter[<field>]=<value>` is short for `eq`. All the filters must hold |
| `q` | The object's search, as the search box of its grid: the same fields, the same matching |

The operators are `eq`, `neq`, `lt`, `lte`, `gt`, `gte`, `contains`, `not_contains`,
`starts_with`, `ends_with` (text, case ignored), `in` (values separated by commas:
`filter[level][in]=junior,senior`), `between` (two values: `filter[hired][between]=2026-01-01,2026-06-30`),
`empty` and `not_empty` (no value needed). A value is written as in a record: a date
`2026-03-01`, an on/off `true`. A many-to-many, rollup, file or password field can't be filtered or
sorted on.

```
curl -G https://acme.example.com/api/v1/objects/employee/records \
  -H 'Authorization: Bearer md_…' \
  --data-urlencode 'filter[level][eq]=senior' \
  --data-urlencode 'sort=-hired' \
  --data-urlencode 'limit=100'
```

**The cursor.** Pages follow each other by the last record of the page before, not by a count:
records created or deleted while you read neither shift the pages nor appear twice, even across
an import of thousands. A cursor holds only for the object and the sort it was given with, and is signed: only one the API gave is taken. The one record it
starts after is placed as it is now: if that record's sorted field changes between two pages,
the next page starts from its new place. `meta.total` counts every record matching the filters,
whatever the page.

A filter or a sort on a field the key may not read is refused with a 400, as is an unknown
field, a wrong operator or a wrong value: the answer would tell the field's values. The search
leaves such a field out instead, and it never matches a related record through the label of an
object the key may not read.

### `GET /api/v1/objects/<object>/records/<id>`

One record. A record read alone also has `rows` when the object has a many-to-many field going
through a [junction object](field-types.md): for each such field, its rows as records of the
junction object (`{"rows": {"tags": [<record>, …]}}`), when the key may read the junction object.

### `GET /api/v1/objects/<object>/records/<id>/history`

The record's [history](history.md), newest first, as its panel shows it to the key's role: the
changes of the fields it may read; an update of fields it may not read only is left out; a
related record of an object it may not read shows as `{"kind": "hidden"}`.

```json
{
    "data": [
        {
            "id": "0193…", "action": "update", "at": "2026-12-05T10:15:41+00:00",
            "actor": "ada@example.com", "path": "form", "pathLabel": null,
            "changes": [
                {"field": "name", "label": "Name", "kind": "change",
                 "old": {"kind": "text", "value": "Ada"}, "new": {"kind": "text", "value": "Ada Lovelace"}}
            ]
        }
    ],
    "meta": {"next": 20}
}
```

`limit` (1 to 100, 20 by default) and `offset` (the `meta.next` of the page before) page it. A
change's `kind` is `set` (on create), `change`, `secret` (a password, never shown) or `links` (a
many-to-many field, with `added` and `removed`). A value's `kind` is `text`, `number`, `boolean`,
`date`, `datetime`, `time`, `empty`, `hidden` (not the key's to see) or `gone` (a record deleted
since).

### `GET /api/v1/files/<id>`

A file's bytes, downloaded with the key: the `url` of a file in a record. Only a file held by a
record the key may read, through a field it may read; any other is a 404, as an unknown one.

## Writing records

A write goes through the same pipeline as a page: the same validation, restricted fields,
[workflows](workflows.md) and [notifications](notifications.md). The record's
[history](history.md) names the key ("by the API, key Shop sync"), with no person as its author.

When the key's role has conditions on Create, Edit or Delete
([Conditional permissions](access.md#conditional-permissions)), a write they refuse is a 422:
the fields it may not change under their names, a record out of its rows or a validation it
misses under `_record`. A delete they refuse is a 409, as one refused by a delete rule.

The body is JSON, the record's values under `values`, each written as a record reads (see
[A record](#a-record)), as the [CSV import](import.md) takes them: a date `2026-03-01`, a relation
the id of its record, a many-to-many the list of ids, a file the id of a file the record holds.

```
curl https://acme.example.com/api/v1/objects/employee/records \
  -H 'Authorization: Bearer md_3f9a0c12b4e7_Vb2…' \
  -H 'Content-Type: application/json' \
  -d '{"values": {"name": "Ada", "hired": "2026-03-01", "level": "senior"}}'
```

### `POST /api/v1/objects/<object>/records`

Creates a record. The answer is a 201 with the record and its URL in `Location`. A field not
given takes its default.

### `PATCH /api/v1/objects/<object>/records/<id>`

Changes the values given, and only those; `null` empties a field. The answer is the record.

### `DELETE /api/v1/objects/<object>/records/<id>`

Deletes the record: a 204. Records of other objects that the deletion takes along (a relation set
to cascade) need the key's delete permission too, as the delete button asks of a member; without
it, a 403. A record that another one holds on to (a relation set to restrict) is a 409.

### `POST /api/v1/objects/<object>/records/<id>/transitions/<field>/<name>`

Takes a transition of a [status](field-types.md) field, as its button on the page: a transition
restricted to some roles needs the key's role to be one of them. One not taken from the record's
state, or not the key's, is a 409. It needs the update permission. The answer is the record.

### Files

To send files, the body is `multipart/form-data`: the values, as JSON, in a part named `values`,
and each file in a part named `files[<field>]` (`files[<field>][]` for several).

```
curl https://acme.example.com/api/v1/objects/employee/records \
  -H 'Authorization: Bearer md_3f9a0c12b4e7_Vb2…' \
  -F 'values={"name": "Ada"};type=application/json' \
  -F 'files[contract]=@contract.pdf' \
  -F 'files[papers][]=@a.pdf' -F 'files[papers][]=@b.pdf'
```

A field holding one file takes the one sent, in place of the one it had. A field holding several
adds the ones sent after the ones it holds; to remove some, give the field's value, the ids of the
files to keep, and the new ones are added after them. The size and types allowed are the field's.

### What the key may write

- the records of an object whose create, update or delete permission its role holds (else 403);
- the fields it may write: a field restricted for writing is refused (422), as a formula or a
  rollup;
- the rows of a many-to-many field going through a junction object only if the role holds every
  permission on the junction object (and delete on whatever deleting a row takes along), as the
  page's form asks (else 403).

A workflow started by an API write runs as the key: a step that writes as whoever triggered it
checks the key's role, and its run names the key (`api-key:<id>`) as who triggered it.

## Messages

The [messages between members](messages.md), read and written as a member. Whoever calls is a
person holding `messages.use`, through one of these:

- a [personal token](#personal-tokens--accountapi-tokens) made with **Messages too**; a read-only one only reads;
- an [application](#scopes) given `messages:read` or `messages:write`.

Anything else is a 403: a workspace key, which acts as a role and not as a person; a token without the
choice; a portal's application. A conversation you are not in, and a message of one, are a 404, as if they
didn't exist, whatever else you may do.

| Request | What it does |
|---|---|
| `GET /api/v1/conversations` | Yours, the 100 with the latest messages, each with its `lastMessage`; `meta.unread` counts what is unread in all of them |
| `GET /api/v1/conversations/members` | Whom you may write to: `id` and `name` |
| `POST /api/v1/conversations` | Writes to members: `to` (their ids), `body`, and `name` for a group. One member and no name: the conversation you already have with them, if any. 201 |
| `GET /api/v1/conversations/<id>` | A conversation, with its `manager`, who renames a group and takes others out of it |
| `PATCH /api/v1/conversations/<id>` | Renames a group: `name`. Its manager only, else 404 |
| `POST /api/v1/conversations/<id>/participants` | Adds `members` (ids) to a group: they read all of it |
| `DELETE /api/v1/conversations/<id>/participants/<member>` | Takes a member out (its manager), or yourself. 204 |
| `GET /api/v1/conversations/<id>/messages` | Its messages: see below |
| `POST /api/v1/conversations/<id>/messages` | Sends one: `body`, and `replyTo`, the id of the message it answers. 201 |
| `POST /api/v1/conversations/<id>/read` | Marks read up to `position`, never back. 204 |
| `PATCH`, `DELETE /api/v1/messages/<id>` | Changes your own message (`body`), or deletes it (204) |
| `PUT`, `DELETE /api/v1/messages/<id>/reactions/<emoji>` | Reacts to a message, or takes it back; the emoji is one of the application's list, percent-encoded. 204, done already or not |

```
curl https://acme.example.com/api/v1/conversations \
  -H 'Authorization: Bearer mdp_3f9a0c12b4e7_Vb2…' -H 'Content-Type: application/json' \
  -d '{"to": ["0193f1d6-…"], "body": "The report is **ready**"}'
```

A message:

```json
{
    "id": "0193f2a1-…",
    "conversation": "0193f2a0-…",
    "position": 12,
    "revision": 15,
    "author": { "id": "0193f1d6-…", "name": "Ada Smith" },
    "mine": false,
    "body": "See @[record:0193e0…:0193e7…]",
    "references": [
        { "token": "@[record:0193e0…:0193e7…]", "kind": "record", "id": "0193e0…:0193e7…", "name": "Chairs", "url": "https://acme.example.com/o/deal/0193e7…/edit" }
    ],
    "replyTo": null,
    "reactions": [{ "emoji": "👍", "mine": true, "members": [{ "id": "0193f1d7-…", "name": "Bob Smith" }] }],
    "workflow": null,
    "createdAt": "2026-12-28T10:12:03+00:00",
    "editedAt": null,
    "deleted": false
}
```

- **`body`** is Markdown as written. What it [names with `@`](messages.md#naming-things-with-) is a token,
  `@[<kind>:<id>]`: write one to name something, such as `@[member:<id>]` to mention a participant.
- **`references`** gives the name and address of each for **you**: null when you may not see it, or it is
  no more.
- **`author`** is null once their account is deleted.
- **`workflow`** is the name of the [workflow](workflows.md#messages) that sent it in the author's name, or null.

**Pages.** `GET …/messages` gives the last 50 messages, the oldest first; `limit` takes 1 to 100. `meta.next`
is the `before` of the page of earlier ones, null at the first message.

**What changed.** `meta.revision` counts the changes of a conversation. Keep it, and ask
`GET …/messages?since=<revision>`: the messages sent, edited, deleted or reacted to since, in the order
they changed. Go on from the `meta.revision` of each answer, until `data` is empty.

Reading messages here marks nothing as read: `POST …/read` does. The limits are the pages': 30 messages and
60 reactions a minute for each member, wherever they write from.

## OpenAPI

### `GET /api/v1/openapi.json`

The API, described as [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.0) for the key asking: the
objects its role may read, each with the operations it may do, and for each record the schema of
the values it may read and of those it may write. It is generated on each request, so a field added
is there at once; another key, another role, gets another document. The [messages](#messages) are in it for a token or an
application that opens them. Give it to a client generator
or to a tool such as Swagger UI, with the key.

## Errors

Every error comes back as `application/problem+json` ([RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)):

```json
{
    "type": "about:blank",
    "title": "Unauthorized",
    "status": 401,
    "detail": "The API key was revoked."
}
```

| Status | When |
|---|---|
| 400 | A request the API can't run: a body that isn't JSON or has no `values` object, a file part for no file field; a filter or a sort on a field the key may not read or that doesn't exist, a wrong operator or value, a cursor of another sort, a `limit` out of bounds. A parameter refused by its rules is listed in `errors`, by name (`{"errors": {"limit": ["This value should be between 1 and 200."]}}`) |
| 401 | No key, a key that is not valid (or another workspace's), a revoked or expired key, a key whose maker can no longer give its role, a personal token whose member may no longer use one, or an application's token unknown, expired, revoked or whose member may no longer allow it. The `detail` says which, and `WWW-Authenticate` names the bearer scheme (and, while applications are on, where the resource's metadata are). |
| 403 | The key's role (or the token's member) does not give what the request asks for: reading or writing an object's records, deleting what a deletion takes along, the rows of a junction object; or a read-only personal token, or an application without `records:write`, asked to write; the [messages](#messages), for whoever may not open them |
| 404 | No such address, object or record |
| 405 | A method the address doesn't take |
| 409 | A conflict: a record another one holds on to, a transition not taken from the record's state or not the key's |
| 415 | A body neither JSON nor `multipart/form-data` |
| 422 | A record not valid: `errors` lists the messages by field, as the page shows them (`{"errors": {"name": ["This value is required."]}}`; `_record` for the record as a whole). A message refused has a `detail` only |
| 429 | Too many requests: see below. Too many [messages](#messages) in a minute: no `Retry-After` |
| 500 | An error of the application. Its message appears only in debug. |

## CORS

A [portal application](#portal-applications) running in the browser, on its own origin (your
customers' frontend at `https://shop.example`), calls the API, `/oauth/token` and `/oauth/revoke`
directly. The origins allowed are those of the **redirect URIs of the workspace's portal
applications**: register the application, and its origin is allowed; revoke it, and it no longer
is. There's no list to keep by hand, and never `*`.

- Only the portals' applications open an origin: a members' application may register itself, and
  its address would open the API to any site. A loopback address opens its origin as registered,
  its port included: `http://localhost:5173/callback`, a frontend on the developer's machine,
  opens `http://localhost:5173`.
- No credentials: the API takes a Bearer token, never a cookie, so there's no
  `Access-Control-Allow-Credentials`.
- Allowed: `GET`, `POST`, `PATCH`, `PUT`, `DELETE`, with `Authorization` and `Content-Type`. A script reads
  `WWW-Authenticate`, `Retry-After`, `RateLimit-Limit`, `RateLimit-Remaining`, `Location` and
  `Content-Disposition`. A preflight is kept 10 minutes.
- With the applications off, no origin is allowed.

The metadata and OpenID Connect's discovery, keys and user info answer any origin (`*`): they're
public, or need a token.

## Limits

- **Requests**: each key, each personal token, and each application for each member, makes `app.api.rate_limit` requests a minute, 600 by default, the [MCP server's](mcp.md) included
  (`config/services.yaml`). Beyond that, the answer is a 429 whose `Retry-After` header gives the
  seconds to wait. Every answer carries `RateLimit-Limit` and `RateLimit-Remaining`.
- **HTTPS**: in production, serve the API over HTTPS only, as the pages. A key sent in clear is a
  key anyone on the way may copy.
- **No browser**: the API sends no CORS headers (only the OAuth metadata do). It is made for
  servers. A key in a web page is a key every visitor may copy.

## From the command line

`api:key:create`, `api:key:list` and `api:key:revoke` make, list and revoke the keys of the
command's workspace. See [Console commands](console.md#apikeycreate-apikeylist-apikeyrevoke).
`oauth:gc` deletes the applications' expired codes and tokens, and the unused applications that
came by themselves ([`oauth:gc`](console.md#oauthgc)).
