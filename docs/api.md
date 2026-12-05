# The REST API

A system outside the workspace (a shop, a script, a BI tool) calls the workspace over HTTP with an
**API key**. Each key acts as one of the workspace's roles. It reads and writes what that role
gives: the same objects, the same restricted fields and the same refusals as a member who holds
only that role.

The API lives under `/api/v1/`, on the workspace's own host (`https://acme.example.com/api/v1/…`).
A key opens its own workspace only.

> **What is there today.** This page covers the keys and how a request is let in. Reading and
> writing records come next. See [the plan](internal/rest-api-plan.md).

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

The key appears once, right after you make it. Copy it then: the application keeps only its hash
and can never show it again. If the key is lost, revoke it and make another.

**Revoke** stops a key at once, and the request that uses it next is refused. A revoked key stays
listed, for its history.

### A key follows its maker's rights

On every request, the application checks again that whoever made the key can still give its role.
The key stops working when its maker:

- loses the role, or one of the permissions it gives;
- is removed from the workspace.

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
| 401 | No key, a key that is not valid (or another workspace's), a revoked or expired key, or a key whose maker can no longer give its role. The `detail` says which, and `WWW-Authenticate` names the bearer scheme. |
| 403 | The key's role does not give what the request asks for |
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
