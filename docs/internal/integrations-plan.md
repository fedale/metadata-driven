# Plan: integrations with outside services

Status: **on hold** since 2026-12-25, by the user's choice: proposed that day, nothing decided nor built. Asked by the user the same day: something like
[Directus's integrations](https://directus.com/docs/guides/integrations). The choices to make are in "To decide",
each with a recommendation.

## What Directus has

Not one mechanism: a page listing eight guides, which fall into four kinds.

| Integration | How it works | Where the code lives |
|---|---|---|
| n8n, Zapier | Actions call the REST API with a token. A trigger, when turned on, **creates a flow with a webhook in Directus through the API**, and removes it when turned off | A node on npm, an app on Zapier |
| Clay | Clay's HTTP templates call the API; a flow made by hand posts to Clay's address | None: a guide |
| Airbyte | A source reading the API in pages, from a start date | A YAML manifest in a repository |
| Framer | A plugin in Framer, copying a collection either way | A plugin on Framer |
| Vercel, Netlify | A **Deployment** module in Directus: an access token, the projects chosen, a Deploy button, the state of each build (told by webhooks), its log | Directus itself |
| Supabase | Settings: its Postgres as the database, its storage for the files | None: a guide |

So most of the work is outside the application, on two things it offers: an API, and events that others can subscribe to.

## What is there already

| Need | Here |
|---|---|
| A token acting with a role's rights | API keys, personal tokens, OAuth 2 ([api.md](../api.md)) |
| Records read and written, the model described | `/api/v1`, `objects/<object>` for a connector's lists of fields, OpenAPI per key |
| Calling a service when a record changes | A workflow's `http_request`, with encrypted secrets, retries, a log ([workflows.md](../workflows.md#http-requests)) |
| Being called by a service | A workflow on `webhook` |
| Handing out a ready-made automation | Packages carry workflows, installed as drafts |
| An assistant as a client | The MCP server |

**Clay's guide could be written today**, and so could n8n's and Zapier's with their generic HTTP and webhook steps.

What is missing:

1. **Subscribing to events through the API.** A workflow is made by an admin, on a page. Without this, no n8n or Zapier
   trigger can turn itself on: it is the one piece everything else waits for.
2. **Proof of who sent a webhook.** What goes out carries no signature; what comes in is trusted for its address alone.
3. **Reading only what changed.** The API filters and sorts on an object's fields, not on `createdAt` and `updatedAt`: Airbyte
   would copy everything each time.
4. **Writing without looking first.** Workflows have `upsert_record`; the API does not.
5. **A service on the private network.** `http_request` refuses it, rightly. An n8n on the same server or the same LAN, the
   common case of a self-hosted installation, can't be reached.
6. **A place to find all this**: no page says what can be connected, nor how.

## The idea

- **The application gets the base**: event subscriptions, and the gaps of the API.
- **A page, `/admin/integrations`**, lists what can be connected; each entry leads to its steps.
- **The connectors are thin and live outside**, in repositories of their own, on the public API only. The application
  holds no code of n8n's or Zapier's.
- **A one-off automation stays a workflow.** A subscription is for a program that turns itself on and off; it has no
  conditions and no steps. The page says which one to use.

## Phases, a branch each

### Phase 0: guides for what works today

`docs/integrations.md`: n8n, Zapier and Clay with the generic HTTP and webhook steps, each way, with the workflow to paste;
which key to make, with a role of its own and never an admin's. Supabase's is not worth a guide until someone asks: the
database is any Postgres to us, but the row-level security and the roles would need a trial first.

No code. Each recipe is tried on a real n8n before it is written down.

### Phase 1: event subscriptions

A module of its own, `Integration`, on the contracts of Record, Metadata and Access.

- **The API**: `POST /api/v1/webhooks` with `{object, events, url}` (`created`, `updated`, `deleted`), answering its `id` and,
  once, its signing secret; `GET` for the list; `DELETE /api/v1/webhooks/<id>`. A caller sees and removes its own only.
- **Its rights are its caller's, read again at each delivery**: what the key or the member may read then. A key revoked, a
  role taken away, a member gone: the deliveries stop. A restricted field is never in the body.
- **The delivery**: queued on `async` from `RecordWritten`, which is raised after the commit. The body holds the event, the
  object, the time and the record as the API writes it (a delete: the id only). The record is read at delivery, so it is the
  latest state, and two quick changes may both show it; the body says so with `updatedAt`.
- **Signed** as [Standard Webhooks](https://github.com/standard-webhooks/standard-webhooks) says: `webhook-id`,
  `webhook-timestamp`, `webhook-signature` (HMAC-SHA256). The `webhook-id` stays the same when a delivery is tried again, so
  the receiver can drop a repeat.
- **Failures**: tried again with growing pauses, over about a day. A `410` removes the subscription (Zapier's way of
  leaving); one failing for several days is turned off, and the admins get a notification.
- **Limits**: subscriptions per workspace, deliveries a minute, both parameters; a count by plan, as the workflows' steps.
- **The request** is `WorkflowHttp`'s, moved to `Shared`: the private network guard, the 1 MB cap. Not two copies of it.
- **The admin**: `/admin/webhooks` under **API** (`admin.api`): the subscriptions, whose they are, the last deliveries with
  their answer, **Send again**, **Turn off**. The deliveries' bodies are not kept: only the event, the record's id and the status.

To settle while building it, as they are the risky part:

- `RecordJson` reads through the signed-in user's rights, and the worker has none. A key is easy (`FieldAccess::asRole()`); a
  member with several roles and conditional permissions is not. If it proves heavy, the first version takes workspace keys
  only, and personal tokens and applications follow.
- An update that takes a record out of what a conditional permission lets the key see: nothing is sent, as the API would
  answer 404. The receiver keeps an old copy; documented.
- An import of 50,000 rows raises 50,000 events: the limit must delay them, not lose them.

Tests: the rights (a restricted field, a key revoked between the write and the delivery, another workspace), a rollback that
sends nothing, the signature checked with a reference vector, the retries, the `410`, the private network refused.

### Phase 2: the gaps of the API

- `createdAt` and `updatedAt` as filters and sorts. Not under names a field could take; the shape to settle. An index on
  `updated_at` for each object's table, so a schema change for the existing ones.
- `PUT /api/v1/objects/<object>/records/by/<field>/<value>`: updates the record holding that value of a **unique** field, or creates
  it. It needs both permissions, and answers a record out of the key's reach as a conflict, without showing it.
- **The private hosts a system admin allows**: `OUTBOUND_ALLOWED_HOSTS`, a list of exact hosts in the environment, for the workflows
  and the subscriptions. Off by default, never editable by a workspace: with it, any workspace's admin reaches that host.
- **Checking the signature of an incoming webhook**: an option of the `webhook` trigger, naming a secret and the scheme (Standard
  Webhooks, or a plain HMAC in a header, as GitHub's). A wrong signature is a 401 and starts nothing.

### Phase 3: the n8n node

A repository of its own, `n8n-nodes-metadata-driven`, in TypeScript.

- **Credentials**: the workspace's address and a key, tried with `GET /me`.
- **Actions**: get, list, create, change, create or update, delete, take a transition. The objects and the fields are lists
  read from `/objects`, so a field added shows at once.
- **Trigger**: created, updated, deleted, on phase 1's subscriptions; the signature checked.
- **Published on npm**, installed by name on a self-hosted n8n. n8n's verification, needed to be found in its palette, asks for
  no runtime dependency and a publication from GitHub Actions with provenance: followed from the start, requested later.

### Phase 4: the integrations page

`/admin/integrations`, once there is something to list: an entry per service, with what it does, its steps, **Make its key** (a role
to choose, the name filled in) and whether it is connected (a key used lately, subscriptions active). The entries are files of
the application, not a table. Where a service only needs a workflow, **Use this workflow** opens a draft from a model.

### Later, each only if asked

- **Zapier**: the same actions and triggers. A private app needs no review; a public one does, and is worth it only with users asking.
- **Airbyte**: a manifest with an object per stream and `updatedAt` as its cursor (after phase 2). A deleted record isn't seen that way.
- **Deployments (Vercel, Netlify)**: today a workflow on a record's change, or a manual one's button, can call a deploy hook. The
  module with the states and the logs is the largest item here, and serves only workspaces feeding a static site.
- **Framer**: only for who uses the application as a site's CMS.

## To decide

1. **What for?** It changes the order.
   - **Automation, n8n first** (recommended): self-hosted as this application is, and it can be tried on the home server.
   - Zapier first: for customers with no server, but with a review by Zapier to be public.
   - The website (Vercel, Netlify, Framer): then deployments come before the connectors.
2. **How does a connector subscribe?**
   - **Subscriptions of their own** (recommended): small, with the caller's rights, removed with no trace in the workflows.
   - Workflows made through the API, as Directus does: nothing new to store, but a connector's key would need the right to
     administer workflows, and the admins' list would fill with workflows nobody wrote.
3. **What does a delivery carry?**
   - **The record, as its caller may read it** (recommended): what n8n and Zapier users expect to map.
   - The id only: simpler and safer, at the price of a call back for each event.
4. **Private hosts, allowed by whom?**
   - **The system admin, by exact host, in the environment** (recommended).
   - Not at all: n8n must then have a public address, even next door.
5. **Where do the connectors live?**
   - **A public repository each** (recommended): npm's provenance and n8n's verification ask for a public source.
   - In this repository: one place, but this one is proprietary.

## Order

0, 1, 2, 3, 4. Phase 1 is the one to take on if only one is: with it, n8n and Zapier can be connected by hand, without a
connector. Phase 2's four points are independent, and private hosts go first if n8n runs on the same network.
