# The MCP server

An assistant such as claude.ai, Claude Desktop, Claude Code or another client of the
[Model Context Protocol](https://modelcontextprotocol.io) can connect to a workspace. It can then
list the objects, describe their fields, search and read the records, and follow a record's
history. It acts **as whoever connected it**: a member who allowed it, a member's personal token,
or an API key and its role. It sees what they may see, and nothing else: an object they may not
read is not listed, and a restricted field is not in its answers.

This version reads only. Writing records and changing the model come later (phases 2 and 3 of
[the plan](internal/mcp-plan.md)).

## Turning it on — `/admin/api-apps`

**The MCP server is off** until an admin turns it on, per workspace. Go to **Applications**, from
the keys page (`/admin/api-apps`, permission `admin.api`), then to **MCP server** at the bottom
of the page. Turned on, the page shows the server's address, `https://<workspace host>/mcp`.
Turned off, `/mcp` answers 404 to every caller.

The server uses the same bearers and rate limit as the [REST API](api.md). It needs nothing more
than a key, a personal token or an application the member allowed.

## Connecting an assistant

### claude.ai and Claude Desktop

1. An admin turns on the MCP server and **Applications** on `/admin/api-apps`. Both switches are
   needed: claude.ai connects through OAuth 2.
2. In claude.ai, open **Settings → Connectors → Add custom connector**. Give it a name and the
   address `https://acme.example.com/mcp`.
3. claude.ai calls the server, gets a 401 that names the metadata of the resource
   (`/.well-known/oauth-protected-resource/mcp`), finds the workspace's authorization server and
   makes itself known. It then opens the workspace's consent page. Sign in and click **Allow**.
   See [Applications (OAuth 2)](api.md#applications-oauth-2--adminapi-apps).

To allow it, the member needs the `api.tokens` permission. The member can take the permission
back on their account page (`/account/api-tokens`), and an admin can revoke the application on
`/admin/api-apps`.

### Claude Code and other clients with a bearer

A client that can send a header can use a personal token (`/account/api-tokens`, acting as the
member) or an API key (`/admin/api-keys`, acting as a role):

```bash
claude mcp add --transport http acme https://acme.example.com/mcp \
  --header "Authorization: Bearer mdp_…"
```

A client without OAuth support can also connect this way. Claude Code supports OAuth as well:
without `--header`, it goes through the consent page as claude.ai does.

## The tools

Every tool reads only. Each is marked `readOnlyHint: true` and `destructiveHint: false`, so an
assistant may call it without asking. Every answer is JSON, both as text and as
`structuredContent`. A refusal is a tool result with `isError: true` and a sentence the assistant
can act on: no such object, an object or a record the caller may not read, an argument that
isn't valid, a bad cursor.

| Tool | Arguments | Gives |
|---|---|---|
| `list_objects` | none | The objects whose records the caller may read, each with its `name`, `label`, `labelPlural` and `keyType` |
| `describe_object` | `object` | The object and the fields the caller may read. For each field: `name`, `label`, `type`, `required`, `unique`, `computed`, `writeOnly`, `writable` (by this caller), `target` (a relation's object) and `settings` (a select's options, a status's states). This is the same as `GET /api/v1/objects/<object>` |
| `search_records` | `object`, then optionally `query`, `filters`, `sort`, `limit` (1–50, 20 by default) and `cursor` | A page of `records`, the `total` and `next` (a cursor, or `null` on the last page), as [`GET …/records`](api.md#get-apiv1objectsobjectrecords) |
| `get_record` | `object`, `id` | One record, as [`GET …/records/<id>`](api.md#get-apiv1objectsobjectrecordsid) |
| `record_history` | `object`, `id`, then optionally `limit` (1–50, 20 by default) and `offset` | `entries` newest first, and `next`, the offset of the next page or `null`, as [the API's history](api.md#get-apiv1objectsobjectrecordsidhistory) |

A filter of `search_records` is `{"field": "level", "operator": "eq", "value": "senior"}`. All the
filters must hold. The operators are those of the API:

- `eq`, `neq`, `lt`, `lte`, `gt`, `gte`, `contains`, `not_contains`, `starts_with` and
  `ends_with` take one value;
- `in` takes a list;
- `between` takes two values;
- `empty` and `not_empty` take none.

A field the caller may not read cannot be filtered or sorted on. `sort` is a field's name, with a
`-` in front for descending order (`-created_at`). A cursor works only with the object, filters
and sort it came from.

The server checks the arguments against each tool's `inputSchema` before running it: their types,
the required ones, no unknown ones, the limits and the operators.

## The resources

An assistant may attach these to a conversation:

| Address | Holds |
|---|---|
| `metadata-driven://objects/<object>` | The object and its fields, as `describe_object` (`resources/list` gives one for each object the caller may read) |
| `metadata-driven://objects/<object>/records/<id>` | A record, as `get_record` (a template: `resources/templates/list`) |

An address the caller may not read, or one that doesn't exist, gets the error `-32602` with the
address in `data.uri`.

## The protocol

The server speaks **JSON-RPC 2.0 over Streamable HTTP**. Each message is one `POST /mcp` that
gets one JSON answer. There are no sessions, no server-sent events and no batches. `GET` and
`DELETE` get 405. A notification gets 202 with no body. A request whose `Origin` is not the
workspace's own gets 403, which protects against DNS rebinding.

Two eras of the protocol are served at the same address:

- **2026-07-28**, the current revision. There is no handshake. Each request carries its revision
  and the client's capabilities in `params._meta` (`io.modelcontextprotocol/protocolVersion`,
  `io.modelcontextprotocol/clientCapabilities`), and the headers `MCP-Protocol-Version`,
  `Mcp-Method` and `Mcp-Name` repeat the body: a header that is missing or doesn't match gets 400
  with error `-32020`. Another revision named in `_meta` gets 400 with `-32022` and the supported
  ones. The client asks `server/discover` for the server's capabilities. Every result carries
  `resultType: "complete"`, and the lists and reads carry `ttlMs` and `cacheScope`.
- **2025-11-25, 2025-06-18 and 2025-03-26**, the revisions with `initialize`. The server answers
  `initialize` with the revision asked for, or 2025-11-25 if it doesn't speak the one asked for.
  It gives no session id. `ping` works. `MCP-Protocol-Version` is checked on the requests after
  `initialize`, and 2025-03-26 is assumed when it is missing.

A request carrying `_meta` belongs to 2026-07-28, as does one whose `MCP-Protocol-Version` says
so. Any other request belongs to the earlier revisions.

| Method | Answer |
|---|---|
| `initialize` | Before 2026-07-28 only: the revision, the capabilities (`tools`, `resources`), `serverInfo` (its `title` is the workspace's name) and `instructions` |
| `server/discover` | 2026-07-28 only: the supported revisions, the capabilities, the instructions |
| `tools/list`, `tools/call` | The tools above |
| `resources/list`, `resources/templates/list`, `resources/read` | The resources above |
| `prompts/list` | An empty list (phase 3 adds `design_app`) |
| `ping` | Before 2026-07-28 only: `{}` |

An unknown method gets `-32601`, with status 404 under 2026-07-28. An unknown tool gets `-32602`.

## Limits

Every request to `/mcp` counts against the caller's rate limit, the same as the
[REST API's](api.md#limits): `app.api.rate_limit` (600 by default) requests a minute per key, per personal token
and per member for an application. Every answer carries `RateLimit-Limit` and
`RateLimit-Remaining`, and beyond the limit the answer is a 429 with `Retry-After`. A page of
records holds 50 at most.
