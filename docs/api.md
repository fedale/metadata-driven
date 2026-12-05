# The REST API

A system outside the workspace (a shop, a script, a BI tool) calls the workspace over HTTP with an
**API key**. Each key acts as one of the workspace's roles. It reads and writes what that role
gives: the same objects, the same restricted fields and the same refusals as a member who holds
only that role.

The API lives under `/api/v1/`, on the workspace's own host (`https://acme.example.com/api/v1/…`).
A key opens its own workspace only.

> **What is there today.** The keys, the model and the records, read: list, filter, search, page,
> one record, its history, its files. Writing records comes next. See
> [the plan](internal/rest-api-plan.md).

## API keys — `/admin/api-keys`

The **API** link in the top bar opens the keys page. You need the `admin.api` permission to see it.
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

- loses the role, or one of the permissions it gives;
- is removed from the workspace (even though a member removed keeps their roles, unused);
- has their account deactivated.

The key also stops working when its role is deleted or renamed. Make a new key in that case. A
workflow's `act_as` step follows the same rule (see
[Workflows](workflows.md#permissions)).

A key made on the command line (`api:key:create`, below) has no maker. It belongs to the
installation's operator, acts as any role of the workspace, and keeps working as long as the role
exists.

## Calling the API

Send the key in the `Authorization` header, as a bearer token, on every request:

```
curl https://acme.example.com/api/v1/me \
  -H 'Authorization: Bearer md_3f9a0c12b4e7_Vb2…'
```

The API has no session and no cookie. A browser that is signed in to the workspace is not signed in
to the API.

### `GET /api/v1/me`

Who you are: the key, the role it acts as and the workspace. Call it to check a key.

```json
{
    "key": {
        "id": "0193f1d6-…",
        "name": "Shop sync",
        "prefix": "3f9a0c12b4e7",
        "createdBy": "ada@example.com",
        "createdAt": "2026-12-05T10:12:03+00:00",
        "expiresAt": null
    },
    "role": "ROLE_SHOP",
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
| `writable` | Whether the key may write it: the role writes records of the object, and the field isn't restricted for writing (writing comes in a later phase) |
| `target` | The object a relation or a many-to-many field points at |
| `settings` | Its settings, as the admin sets them: a select's `options`, a number's `decimals`, a date's `includeTime`… |

An object the key may not read is a 403, and an unknown one a 404.

## Reading records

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
`2026-03-01`, an on/off `true`. A many-to-many, file or password field can't be filtered or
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
an import of thousands. A cursor holds only for the sort it was given with. The one record it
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
junction object (`{"rows": {"tags": [<record>, …]}}`).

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
| 400 | A query the API can't run: a filter or a sort on a field the key may not read or that doesn't exist, a wrong operator or value, a cursor of another sort, a `limit` out of bounds. A parameter refused by its rules is listed in `errors`, by name (`{"errors": {"limit": ["This value should be between 1 and 200."]}}`) |
| 401 | No key, a key that is not valid (or another workspace's), a revoked or expired key, or a key whose maker can no longer give its role. The `detail` says which, and `WWW-Authenticate` names the bearer scheme. |
| 403 | The key's role does not give what the request asks for: reading an object's records, for instance |
| 404 | No such address |
| 405 | A method the address doesn't take |
| 429 | Too many requests: see below |
| 500 | An error of the application. Its message appears only in debug. |

## Limits

- **Requests**: each key makes `app.api.rate_limit` requests a minute, 600 by default
  (`config/services.yaml`). Beyond that, the answer is a 429 whose `Retry-After` header gives the
  seconds to wait. Every answer carries `RateLimit-Limit` and `RateLimit-Remaining`.
- **HTTPS**: in production, serve the API over HTTPS only, as the pages. A key sent in clear is a
  key anyone on the way may copy.
- **No browser**: the API sends no CORS headers. It is made for servers. A key in a web page is a
  key every visitor may copy.

## From the command line

`api:key:create`, `api:key:list` and `api:key:revoke` make, list and revoke the keys of the
command's workspace. See [Console commands](console.md#apikeycreate-apikeylist-apikeyrevoke).
