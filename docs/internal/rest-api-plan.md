# Plan: a REST API for the records

Status: **approved** on 2026-12-05, every decision on its recommended option (the first one);
phase 0 merged, phase 1 waiting for review. The user asked for personal tokens next, OAuth 2 maybe: phases 4 and 5,
after the API itself.

## Goal

A system outside (an e-commerce, a script, a BI tool, another CRM) reads and writes a
workspace's records over HTTP, as a user of the pages would: the same objects and fields, the
same permissions (records and restricted fields), the same validation, the same workflows run
on its writes, the same history ("by the API, key Shop sync"). Its documentation is the
workspace's own model, generated, never written by hand.

## What exists

- **One write pipeline**: `RecordManagerInterface` (`create()`, `update()`, `delete()`) takes a
  `RecordInput` of loose values (strings, as a form or a CSV gives them) and denormalizes,
  validates, applies conditions, field restrictions (`FieldAccess`), workflows and the activity;
  `RecordValidationFailed` carries the errors keyed by field (`tags.0.role` for a junction row).
  `RecordTransitionsInterface::apply()` takes a status's transition.
- **Reads**: `RecordFinderInterface::find()`, `search($object, list<RecordFilter>, $sort,
  $descending, $limit)` with its operators (`eq` ... `between`, `empty`) and a total, but **no
  offset**; the grid's source (`DbalRecordGridSource`) pages with an offset. `RecordOutput`
  carries PHP values (dates as `DateTimeImmutable`, a relation's id, a many-to-many's ids, the
  junction rows), the fields a reader may not read already left out.
- **Permissions**: `AccessCheckerInterface` (`canRecords()`, `canField()`, `roleGives()`,
  `userCanGrant()`), `FieldAccessInterface::asRole()` (a workflow's `act_as`): everything can
  already be decided for a role instead of a user.
- **Security**: one stateful firewall (`main`, form login, 2FA, remember-me), a stateless one
  for the workflows' webhooks (`/hooks/`, a token in the path checked against its hash,
  `WebhookTokens`). Symfony's `access_token` authenticator is available, unused.
  `symfony/rate-limiter` is installed (the sign-in's throttling).
- **Not installed**: `symfony/serializer` (present only as a dependency), API Platform,
  NelmioApiDoc, any CORS bundle.
- **Workspaces**: by host (`acme.example.com`), a schema per workspace, `core.*` tables under
  row-level security. An API request for `acme.example.com/api/...` is `acme`'s, as a page is.
- **History**: `RecordActivityScopeInterface::within()` names a path; there is no `api` path
  yet (`RecordActivityPath`, a `VARCHAR(20)`: no migration to add one).

## Decisions

1. **Who calls it, as whom.**
   - **Workspace API keys, each acting as a role** (recommended): an admin (`admin.api`, a new
     permission) creates a key, names it ("Shop sync"), gives it one of the workspace's roles,
     sees its secret once; the key reads and writes as that role, as a workflow's `act_as` step
     does. No more power: the admin can give only the roles they could grant (`userCanGrant`),
     checked again on each call, as `act_as` is for its activator. An integration outlives the
     person who set it up; revoking one key stops one integration.
   - Personal tokens, each acting as its user: simpler (the user's own rights, no new
     permission model), but an integration breaks when its person leaves, and a token carries
     every right of its user.
   - OAuth 2 (authorization code, client credentials): the standard for third-party apps acting
     for users; a server to run (`league/oauth2-server`), consent screens. Too much for
     server-to-server integrations; a follow-up if third-party apps come.
2. **How it is built.**
   - **Our own controllers on the record pipeline**, with `symfony/serializer` (required with
     Flex) for the JSON and `#[MapQueryString]` / `#[MapRequestPayload]` for what is fixed (the
     paging, the sort; a body's envelope) (recommended): the resources are the workspace's
     objects, known at runtime, which a static resource class cannot describe.
   - API Platform with a dynamic resource metadata factory: its filters, its OpenAPI, its
     JSON:API and Hydra for free, but every resource is generated at runtime against its
     grain, per workspace, and its own security and validation would sit beside ours.
3. **The shape of the URLs and the JSON.**
   - **Plain REST and JSON, versioned** (recommended): `/api/v1/objects/<object>/records` and
     `/api/v1/objects/<object>/records/<id>`; a record as `{"id": ..., "createdAt": ...,
     "updatedAt": ..., "values": {"name": "Ada", "salary": 3000, "tags": ["<id>", ...]}}`, the
     values as the CSV import takes them (an option's key, a date `Y-m-d`, a date-time ISO 8601
     with its offset, a relation's id, a many-to-many's ids, a junction's rows as objects); a list
     as `{"data": [...], "meta": {"total": 120, "next": "<cursor>"}}`; errors as
     `application/problem+json` (RFC 9457) with the field errors keyed as the forms key them.
   - JSON:API (`application/vnd.api+json`, `included`, sparse fieldsets): a standard, with
     clients, but verbose, and its relationships fit our relations only partly (junction rows).
4. **Paging.**
   - **A cursor** (recommended): `?limit=50&after=<cursor>`, the cursor the sort's value and the
     id of the last record, so that a page holds while records are written (an import syncing
     thousands); `search()` gains a keyset condition, not an offset. `limit` up to 200.
   - Pages by offset (`?page=3`): simpler, the grid already does it, but rows shift under a
     client reading while others write, and deep pages get slow.
5. **Filters and sort.**
   - **The operators the workflows' `search_records` has, in the query** (recommended):
     `?filter[status][eq]=open&filter[amount][gte]=100&sort=-createdAt`, the same
     `RecordFilter` and the same refusal of a field the caller may not read
     (`InvalidRecordSearch`, a 400); `?q=` the object's search.
   - A body with a query language (`POST .../search`): richer (or, nesting), a language of its
     own to document and secure.
6. **What it covers.**
   - **The records and the model, read; the records, written** (recommended): list, read,
     create, update (`PATCH`, the fields given only), delete, take a transition; the objects and
     their fields as the caller may see them (`GET /api/v1/objects`, `/api/v1/objects/<object>`);
     a record's history (`GET .../records/<id>/history`, as `RecordHistory` shows it); files read
     (each file field's `id`, `name`, `size`, `url`), downloaded with the key.
   - Also the model written (objects, fields): the packages and the admin already do it, with
     their own checks; a second way in to secure.
   - Records only, no model: the client cannot discover the fields.
7. **Files written.**
   - **Uploads in the same request, as `multipart/form-data`** (recommended, phase 3): a file
     field's part, the other values in a `values` JSON part; or the id of a file the record
     already holds, as the form does.
   - A separate upload endpoint returning a file id, then the write naming it: two calls, and
     orphan files to collect.
   - No uploads in v1: the API could not fill a required file field.
8. **Its documentation.**
   - **An OpenAPI 3.1 document generated per workspace from its model and the caller's rights**
     (`GET /api/v1/openapi.json`, with the key: an object it may not read is not in it), and a
     guide, docs/api.md (recommended). No interactive console in the app (a client imports the
     document: Postman, Insomnia, a generator).
   - The same, plus a Swagger UI page in the app: an asset bundle to keep up to date, a page
     that must not leak a key.
   - The guide only: every client written by hand.
9. **Limits and safety.**
   - **Per key: a rate limit (`app.api.rate_limit`, 600 requests a minute by default, 429 with
     `Retry-After`), a body size limit, `limit` up to 200, HTTPS only outside dev; the key's
     last use and address recorded; keys optionally expiring; no CORS** (recommended: server-to-
     server; a browser app is a follow-up with its own decisions).
   - CORS open to configured origins now: a key in a browser is a key anyone may copy.
10. **What the writes look like elsewhere.**
    - **Like any write** (recommended): the workflows run (before, after, their events), the
      notifications go, the history names `api` and the key ("by the API, key Shop sync", its
      id as `path_ref`), with no actor (no one signed in) unless the key is personal
      (decision 1).
    - Quiet writes (no workflows) on request (`?events=0`): an import's need, which the CSV
      import already covers.

## Not part of this plan

- GraphQL; bulk endpoints (the CSV import does bulk); outgoing webhooks (the workflows' HTTP
  step and webhooks cover them); the metadata written over the API; OAuth 2; a browser client
  (CORS); an SDK.
- The system console's API (workspaces, system admins).

## Phases

### Phase 0: the keys and the door

- `composer require symfony/serializer` (Flex), the `api` firewall (`^/api/`, stateless, the
  `access_token` authenticator with an `ApiKeyHandler`: `Authorization: Bearer md_<prefix>_<secret>`),
  `core.api_key` (id, workspace_id, name, role, prefix, secret hash, created_by, created_at,
  expires_at, last_used_at, last_used_ip, revoked_at; trigger, row-level security) by a
  migration.
- The key's user: an `ApiKeyUser` the access checks read as its role (`AccessChecker` and
  `FieldAccess` answering for the role when the token is a key's), refused when its creator can
  no longer give the role.
- `admin.api`, `/admin/api-keys` (create, name, role, expiry, revoke; the secret shown once),
  `api:key:create|list|revoke`; the system admins' log for the console's.
- Errors as `application/problem+json` for every `/api/` response (an exception listener),
  the rate limiter, `GET /api/v1/me` (the key, its role, its workspace).
- **Tests**: a call without a key, with a wrong, revoked, expired key; the role's rights; the
  limit. Docs: api.md (the keys), access.md, admin.md, console.md.

### Phase 1: reading

- `GET /api/v1/objects`, `/api/v1/objects/<object>` (the fields the key may read, their types,
  options, relations); `GET .../records` (filters, sort, `q`, the cursor), `GET
  .../records/<id>`, `GET .../records/<id>/history`; `search()` gains the keyset condition.
- A record's JSON (`RecordJson`), its values as the import takes them, files as `{id, name,
  size, url}` and `GET /api/v1/files/<id>`.
- **Tests**: each value type in and out, a restricted field absent and refused in a filter, the
  cursor across writes, a related object the key may not read (its label never shown).

### Phase 2: writing

- `POST .../records`, `PATCH .../records/<id>`, `DELETE .../records/<id>`, `POST
  .../records/<id>/transitions/<field>/<name>`; the validation's errors as problem details by
  field; `RecordActivityPath::Api` (the key's name and id); the workflows as for any write.
- **Tests**: create, update, delete, a refusal by a workflow, a restricted field refused, a
  transition, the history's line.

### Phase 3: files and the document

- Uploads as `multipart/form-data` (decision 7); `GET /api/v1/openapi.json`, generated from the
  model and the key's rights; api.md complete (examples with `curl`).
- **Tests**: an upload, the document valid against the OpenAPI 3.1 schema (`opis/json-schema`
  is installed) and without what the key may not read.

### Phase 4: personal tokens (asked by the user, to plan in detail)

- A user's own tokens, from their account page, acting as the user (decision 1, second
  option): the same door (`ApiKeyHandler` telling the two apart by their prefix), the history's
  actor the user. Scopes (read only, some objects) to decide then.

### Phase 5: OAuth 2 (maybe, to plan in detail)

- Third-party apps acting for a user, with their consent (authorization code with PKCE), and
  possibly client credentials for a key's integrations; `league/oauth2-server` or a bundle on
  it; decisions of its own (who registers clients, scopes, consent screens).

Each phase on its own branch, with its tests and its docs.
