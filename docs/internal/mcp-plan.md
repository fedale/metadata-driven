# Plan: MCP, OAuth 2 and an assistant in the app

Status: **approved** on 2026-12-20, every decision on its recommended option (the first one).
Phase 0 merged into `main` on 2026-12-20 (see "Phase 0 as delivered"). Phase 1 merged
into `main` on 2026-12-20 (see "Phase 1 as delivered"). Phase 2 merged into `main` on 2026-12-20 (see
"Phase 2 as delivered"). Phase 3, first part, done on branch `mcp_model` (see "Phase 3 as
delivered (first part)"), waiting for review.

Asked on 2026-12-20. The user chose:

- **The application as an MCP server** only (an assistant reaches a workspace); not the
  application as an MCP client (AI steps in workflows stay out, as workflow-plan.md decided).
- Assistants on the web (claude.ai's connectors and the like) must connect: so **OAuth 2**,
  phase 5 of [rest-api-plan.md](rest-api-plan.md), is done first, inside this plan.
- **Writing from the first version**, and **changing the model** (objects, fields, forms,
  views, navigation, roles) through MCP.
- **Stable dependencies only** for now.
- Asked too: an assistant inside the application itself, and "Create a CRM with
  metadata-driven" said to an assistant on the web, which asks its questions and builds the
  objects, forms and the rest.

## What exists, reused

- Authentication of the `api` firewall: workspace keys acting as a role (`md_…`), personal
  tokens acting as their member (`mdp_…`, scopes read and write), `ApiUser`.
- Reading and writing records: `RecordFinderInterface::search()` (filters, `q`, sort, signed
  cursor), `RecordManager` with its checks, `FieldAccess`, `RecordJson` (values as the import
  takes them), the transitions, the manual workflows (`/w/<id>`), the history
  (`RecordActivityPath`), the rate limit (`ApiRateLimit`), problem details.
- Changing the model: `MetadataManagerInterface` (objects, fields, validated commands,
  `MetadataInputInvalid` keyed by field), forms and views saved from YAML, navigation, roles
  (`WorkspaceRolesInterface`), and above all **packages**: a directory (format
  `fedale/metadata-driven-package-format`) with objects, fields, forms, views, navigation, roles,
  workflows, seeds and translations; validated (`metadata:package:validate`), installed in one
  transaction, all or nothing, `--dry-run` going through the install and rolling it back.

## The dependencies (stable only, checked on Packagist on 2026-12-20)

| Need | Stable | Not stable |
|---|---|---|
| OAuth 2 server | `league/oauth2-server-bundle` **2.0.0** (Symfony `^7.4\|^8.1`, `league/oauth2-server ^9.2`) | |
| MCP server | none | `symfony/mcp-bundle` 1.0.0-BETA1 (on `mcp/sdk ^0.9`), `mcp/sdk` 0.10 |
| Claude API (the assistant in the app) | `anthropic-ai/sdk` **1.23.0**, Anthropic's official PHP SDK | `symfony/ai-bundle` 1.0.0-BETA1 |

So the MCP layer is ours (decision 2), behind an interface that `symfony/mcp-bundle` can replace
once it is stable.

## Decisions

1. **What an assistant does to the model.**
   - **Through packages, as drafts** (recommended): the assistant writes a draft package of the
     workspace (objects, fields, relations, forms, views, navigation, roles, sample records),
     validates it, shows what it would create (the install's dry run, as a list a person reads),
     and installs it once the person says yes. One transaction, all or nothing, the same checks
     as any package; the draft can be exported and kept. Small changes afterwards (a field added,
     a form changed) go through granular tools on `MetadataManagerInterface`.
   - Granular tools only (create object, add field, save form, ...): simpler to write, but a
     CRM is fifty calls, each committed alone; a mistake halfway leaves half a model.
2. **The MCP layer.**
   - **Our own, on Symfony** (recommended): JSON-RPC 2.0 over the Streamable HTTP transport,
     stateless (one POST, one JSON answer; no server-sent events needed by what we offer),
     `initialize`, `ping`, `tools/list`, `tools/call`, `resources/list`, `resources/read`,
     `prompts/list`, `prompts/get`; the protocol revision pinned and checked at the start of the
     phase. A controller, `#[MapRequestPayload]` DTOs, Serializer; a registry of tools tagged
     with an attribute (`#[AsMcpTool]`). Small, and ours to test; swapped for `symfony/mcp-bundle`
     when it is stable, the tools unchanged.
   - `symfony/mcp-bundle` now, pinned: less code, a beta in production.
   - Wait for the bundle's 1.0: nothing until then.
3. **Where the server answers.**
   - **`/mcp` on each workspace's host** (recommended): an assistant connects to one workspace,
     as a person signs in to one; its own domain works too. Off by default, turned on per
     workspace by its admin (a workspace setting, `admin.api` already guards the keys page).
   - One server for the installation, the workspace as a tool argument: one connector for
     everything, but every call carries a workspace and every check must take it.
4. **Who an assistant acts as.**
   - **The member who allowed it (OAuth), or the token's or key's owner** (recommended): the
     same rights as on the screens and the API, field restrictions included. The model's tools
     need the model's permissions (`admin.metadata`, `admin.roles`, ...) as on the admin pages.
   - A role chosen for the assistant: an API key already is that.
5. **OAuth 2 for assistants on the web** (rest-api-plan.md's phase 5, with what MCP adds).
   - **As phase 5 recommends** (`league/oauth2-server-bundle`, authorization code with PKCE,
     refresh tokens rotated, opaque access tokens kept an hour, scopes within the member's
     rights), **plus what MCP clients expect**: the protected resource's metadata (RFC 9728,
     `/.well-known/oauth-protected-resource`, named in the `WWW-Authenticate` of a 401), the
     authorization server's metadata (RFC 8414), dynamic client registration (RFC 7591: an
     assistant registers itself; such a client is public, does nothing before a member allows
     it, and is listed on the keys page, revocable), the `resource` parameter (RFC 8707, the token
     bound to the workspace's `/mcp` and `/api`). Scopes: `records:read`, `records:write`,
     `model:read`, `model:write`. What claude.ai's connectors require is checked against their
     documentation at the start of the phase.
   - Applications registered by an admin only (no dynamic registration): safer, but each
     person connects claude.ai by copying a client id and secret into its advanced settings.
6. **The assistant inside the application.**
   - **The Claude API with the same tools, called in the process** (recommended): a chat panel
     on the workspace's pages; the Messages API (`anthropic-ai/sdk`, model `claude-opus-5-5`,
     adaptive thinking, streaming to the page, the server-side refusal fallback), our own tool
     loop calling the tools of decision 2 directly, as the signed-in member, so a write, a
     delete or a change of the model is shown and confirmed by the person before it runs.
     The API key is the installation's (`secrets:set`), off by default, turned on per workspace;
     a monthly budget of tokens per plan (`config/packages/plans.yaml`), counted per workspace as
     the workflow steps are; conversations kept per member, deleted with the account.
   - The API's MCP connector pointing at our own `/mcp` (Anthropic connects to it): less code,
     but a beta, a server reachable from the internet (not a developer's machine), a token per
     conversation, and no confirmation in the page before a write.
   - Managed Agents (Anthropic runs the loop): a beta, billed per session on top of the tokens,
     sessions kept by Anthropic; nothing here needs its sandbox.
   - No assistant in the application: the assistants on the web are enough.
7. **A new workspace from an assistant** ("Create a CRM" in a workspace of its own).
   - **Not now** (recommended): the assistant builds in the workspace it is connected to; a new
     one is made on the console, then connected. Making workspaces is the system's, not a
     member's.
   - An MCP server on the console's host for system admins (`create_workspace`, then the
     package): later, if asked.

## "Create a CRM with metadata-driven": feasible

Yes, with decision 1. In the conversation the assistant (claude.ai, or the one in the
application) asks what to manage (companies, people, deals, activities), how they relate, what
moves along a pipeline (a `status` field with its transitions), who uses it (roles), what the
lists should show; then:

1. `describe_platform` (a resource too): the field types and their settings, relations,
   `status`, forms and views, navigation, roles, the package format, read from the application
   itself (`FieldTypeInterface::settingDefinitions()`, the format's schema), so it never drifts.
2. `draft_package` / `update_draft`: the draft, kept on the server per member, as YAML in the
   package format.
3. `validate_draft`: the format's checks and the install's, every problem by its path.
4. `preview_draft`: the dry run, as "12 objects, 64 fields, 6 forms, 9 views, 3 roles, 40
   sample records" with the details.
5. `install_draft`: after the person's yes, the install, all or nothing; its history in the
   workspace as any package's.

An MCP prompt, `design_app`, gives the assistant the questions to ask and the order; the
assistant's own judgement does the rest. Rebuilding is cheap: a workspace can be reset
(`workspace:reset`) and the draft installed again.

## Phases (each on its own branch, its tests and docs, the user's review before the next)

- **Phase 0, OAuth 2** (rest-api-plan.md's phase 5 and decision 5; done, see "Phase 0 as delivered": the library, not the bundle): the bundle (Flex), its
  managers on DBAL in `core` tables with row-level security, the consent page, the metadata
  documents, dynamic registration, the `api` firewall's third bearer, the apps on the keys page
  and on the account page, `RecordActivityPath` with the app's name. Tests: the code flow with
  PKCE, a refresh rotated, a scope's limit, a registered client, a member deactivated, an app
  revoked, a token for another workspace refused.
- **Phase 1, the MCP server and reading** (done, see "Phase 1 as delivered"): `/mcp` (decision 2), on and off per workspace,
  the three bearers, the rate limit; tools `list_objects`, `describe_object`, `search_records`,
  `get_record`, `record_history`; the objects as resources. Tests over HTTP as a client would,
  field restrictions included.
- **Phase 2, writing records** (done, see "Phase 2 as delivered"): `create_record`, `update_record`, `delete_record` (marked
  destructive), `transition`, `run_workflow`; the history's path `mcp`.
- **Phase 3, the model** (first part done, see "Phase 3 as delivered (first part)"): `describe_platform`, the drafts and their tools (decision 1), the
  granular tools (an object, a field, a form, a view, navigation, a role), the `design_app`
  prompt; the scopes `model:*` and the admin permissions.
- **Phase 4, the assistant in the application** (decision 6; done, see "Phase 4 as delivered"): the panel, the loop, the
  confirmations, the budget, the conversations.

Docs: a new `docs/mcp.md` (connecting claude.ai, Claude Desktop and Claude Code; the tools;
the permissions), `api.md` (OAuth), `admin.md`, `access.md`, `console.md` where commands are
added, `README.md`, and status.md.

Not in this plan: the application as an MCP client, AI steps in workflows, a workspace made
from an assistant (decision 7).

## Phase 0 as delivered

What changed from the plan, and what the next phases build on.

- **`league/oauth2-server` 9.5 directly, not its bundle.** The bundle keeps its clients and tokens
  with the ORM; ours are DBAL tables in `core` with row-level security, as every workspace
  table. The library's repositories are one class, `Api\Infrastructure\OAuth\OAuthRepositories`,
  over `Api\Domain\OAuth\OAuthStorage` (`DbalOAuthStorage`). PSR-7 through `nyholm/psr7` and
  `symfony/psr-http-message-bridge` (stable).
- **Opaque access tokens** (`mdo_` and the library's 80 hex digits, kept as a SHA-256), not JWT:
  no signing key (`UnusedSigningKey` throws if one is ever read), a revoked token stops at once.
  Codes and refresh tokens are the library's encrypted payloads, with a key derived from
  `kernel.secret`; their ids are in the workspace's tables, so one is refused in any other
  workspace (unknown there).
- **Client ID Metadata Documents first**, as the MCP authorization specification (2026-07-28)
  recommends, dynamic registration (RFC 7591, deprecated by that revision but still what many
  clients use) second, an admin's registration third. A document is read only when a signed-in
  member opens the consent page, never at the token endpoint, never on a private network
  (`app.oauth.allow_private_networks`, true in the tests only).
- **PKCE S256 for every client** (`PkceAuthCodeGrant`, the library allowing `plain` and none for
  confidential clients); a loopback redirect URI matched on any port, `localhost` included (the
  library ignores the port for the IP addresses only). `iss` added to the authorization
  response (RFC 9207). `resource` (RFC 8707) checked at the authorization: the workspace's
  origin, or a path of `OAuthChallenge::RESOURCES` on it (`api` today; phase 1 adds `mcp`).
- **Off by default, per workspace** (setting `api.apps_enabled`, `/admin/api-apps`): off, the
  endpoints answer 404 and the tokens given stop working.
- **Who may allow**: a member holding `api.tokens` (`OAuthMembers`), checked at the consent, at
  every refresh and on every request, as for a personal token. No scope beyond `records:read` and
  `records:write` yet: phase 3 adds `model:*`.
- **The caller**: `ApiAppUser`, a third `ApiUser` (the member's identifier and roles, the scopes);
  `ApiCaller::app()`, the history's path `api_app`; `ApiUser::rateLimitKey()` replaces
  `apiKey()` (an application counted per member). `ApiTokenScope` answers an application without
  `records:write` with `insufficient_scope`.
- Not done: consent remembered (each authorization asks again; the assistants ask once and then
  refresh), scopes chosen by the member on the consent page.

## Phase 1 as delivered

What changed from the plan, and what the next phases build on. The user's documentation is
[docs/mcp.md](../mcp.md).

- **Two eras of the protocol on one address.** The revision current at the start of the phase,
  2026-07-28, removed `initialize`, the sessions and `ping`: each request names its revision and
  the client's capabilities in `params._meta`, the headers `MCP-Protocol-Version`, `Mcp-Method`
  and `Mcp-Name` repeat the body, `server/discover` replaces the handshake, and every result
  carries `resultType` (and the lists `ttlMs`, `cacheScope`). Most clients still speak the
  revisions with `initialize`, so the server serves both, as that revision's versioning page
  allows: `_meta` (or `MCP-Protocol-Version: 2026-07-28`) selects the new one, anything else the
  older ones (2025-11-25, 2025-06-18, 2025-03-26). No session id is ever given: each request stands
  alone.
- **No `#[MapRequestPayload]`, no `#[AsMcpTool]`.** A JSON-RPC body is a request, a
  notification or garbage, each with its own answer (202, a JSON-RPC error with its status), not a
  DTO the Validator refuses with a 422; `McpServer::handle()` reads it. Tools implement
  `Shared\Mcp\McpTool` and are tagged `#[AutoconfigureTag(McpTool::TAG)]` (the interface is in
  Shared, which may not use Symfony's attributes, as the other contracts' `TAG`s); resources
  implement `Shared\Mcp\McpResources`. `McpArguments` checks a tool's arguments against its
  `inputSchema` (the subset the tools use) before `call()`; a tool refuses with `McpToolFailed`,
  answered as `isError: true`.
- **The record tools are in `Record\UI\Mcp`**, next to the REST controllers, over the same
  pieces: `ReadableApiObject`, `RecordJson`, `ApiCursor`, and `ObjectJson` and `HistoryJson`, taken
  out of `ObjectApiController` and `RecordApiController`. A tool answers what the API answers
  for the same read.
- **The switch** is the setting `api.mcp_enabled` (`McpSwitch`), on `/admin/api-apps`: off,
  `/mcp` answers 404 (after the firewall: without a bearer, still 401). claude.ai needs
  **Applications** on too (OAuth); a key or a personal token doesn't.
- **Security**: the `api` firewall's pattern takes `/mcp`, `access_control` asks `ROLE_API` there;
  `ApiProblems` answers its errors as JSON, `ApiRateLimit` counts it; `OAuthChallenge::RESOURCES`
  holds `mcp`, so the 401 names `/.well-known/oauth-protected-resource/mcp` and a token may be
  asked for `resource=https://<host>/mcp`. An `Origin` other than the workspace's is refused (403).
- **Every tool reads**: `readOnlyHint: true`, `destructiveHint: false`, as claude.ai's directory
  asks of every tool. `ApiTokenScope` still blocks writes by HTTP method on `/api/` only: phase 2's
  write tools check the caller's `writes()` themselves (`McpObjects::writes()`).
- Not done: `prompts/get` (no prompt before phase 3's `design_app`), resource subscriptions, a
  tool's output schema.

## Phase 2 as delivered

- **The tools**: `create_record`, `update_record`, `transition_record` (named for what it acts
  on, as the others, rather than the plan's `transition`), `delete_record`, in `Record\UI\Mcp`;
  `list_workflows` (not in the plan: an assistant needs the ids and forms `run_workflow` takes;
  `describe_object`, in the Record module, may not read the Workflow module) and `run_workflow`,
  in `Workflow\UI\Mcp`, over `ManualRuns` (one record, or a selection for a workflow with
  `selection`).
- **The same checks as the REST API**: `Record\UI\Api\ApiWriteAccess` (the action on the
  object, delete on what a delete cascades to, the junction's permissions for many-to-many rows)
  is taken out of `RecordWriteApiController` and used by both. `McpRecordWrites` refuses a caller
  whose `ApiCaller::writes()` is false (`ApiTokenScope` blocks by HTTP method on `/api/` only), and
  turns the pipeline's refusals into the tool's `isError` text (validation by field, restrict,
  transitions). `run_workflow` checks `writes()` too.
- **The hints**: `destructiveHint` true for update, transition, delete and run_workflow (they
  overwrite or remove, or may), false for create (additive), as the specification defines it;
  `idempotentHint` stays the server's (true for reading tools only).
- **The history's path `mcp`** (`RecordActivityPath::Mcp`), its ref and label the key's, token's
  or application's: the bearer's kind is not kept, the member as actor tells a token or an
  application from a key. A workflow's writes keep their own path, `workflow`.
- **Values** as the REST API takes them in JSON; no files (no multipart over MCP): a file field
  takes the ids of files the record holds.
- Not done: undoing a write, a dry run of a write.

## Phase 3 as delivered (first part)

The phase is split: this part builds a model as a package (the "Create a CRM" path, decision 1);
the granular tools (an object, a field, a form, a view, navigation, a role changed in an
installed model) are its second part (see below).

- **Drafts in `core.package_draft`** (migration `Version20261221100000`, row-level security as
  every workspace table): a draft is its files as text, by path, its owner's (the member's email,
  whatever token or application connects them, or `key:<id>`), named as its package. Kept until
  deleted, an install included; not emptied by a workspace reset (the members' work, as their
  tokens; installed again after a reset), gone with the member's account
  (`ForgetDeletedAccountDrafts`, the Package module now allowed `UserContract`). Limits: 20
  drafts, 200 files, 2 MB, 256 KB a file; YAML and CSV only (no binary files).
- **The package read in memory** (`PackageDrafts::package()`): the format library's `Package`
  built from the draft's documents (decoded by `DocumentCodec`, those the manifest's resources
  match, as `PackageDirectory` reads a directory) and its CSV files as `StringFile`s; then
  `PackageChecker` (validate) and `PackageInstaller::install()` (preview as a dry run, install),
  the source recorded as `draft <name>`. No temporary directory.
- **`describe_platform`** (`PlatformGuide`): the format in short, the field types (the format
  library's catalog, with a line each), the JSON Schemas of the kinds (read from the library), an
  example package (`PlatformGuide::EXAMPLE`, a small CRM, installed by `McpModelTest`), and the
  names the workspace already uses (for whoever holds `admin.metadata` only: fixed after the
  security review). Also the resource `metadata-driven://platform`.
- **`design_app`**, the first prompt: `Shared\Mcp\McpPrompt` (tagged `McpPrompt::TAG`),
  `prompts/list` and `prompts/get` in `McpServer`, the capability `prompts`.
- **Who**: `admin.metadata` (`AccessCheckerInterface::canAdminister()`, as the packages page),
  and to write, preview or install a caller that `changesModel()`: a key, a personal token of
  the write scope, an application allowed **`model:write`**. Only that scope is added, not
  `model:read`: reading the model is already `records:read` (`describe_object` gives the fields
  the member may read), and `describe_platform` describes the platform, not the workspace's data.
  Every scope now implies `records:read`; the 401's `scope` lists `model:write`, so claude.ai
  asks for it, and the consent page says it.
- **Hints**: `write_draft` and `install_draft` are not destructive (a draft only; an install
  adds, never touches what it does not own), `delete_draft` is; `preview_draft` is read-only
  (rolled back).

## Phase 3 as delivered (second part)

The granular tools: a small change to an installed model, made as the admin pages make it, in
`Admin\UI\Mcp` (the Admin module already depends on every contract they use).

- **Sixteen tools** over `MetadataManagerInterface`, `WorkspaceNavigationInterface` and
  `WorkspaceRolesInterface`: `create_object`, `update_object`, `archive_object`; `add_field`,
  `update_field`, `archive_field`; `get_form`, `save_form`, `delete_form`; `list_views`,
  `save_view`, `delete_view`; `get_navigation`, `change_navigation` (one action a call, as the
  navigation page's); `list_roles`, `save_role`. The object and field tools give the object back
  (`McpModel::summary()`), `change_navigation` the navigation.
- **Who** (`McpModel`): `admin.metadata` (`canAdminister()`), `admin.roles` (`canManageRoles()`)
  for the roles, and to change anything a caller that `changesModel()`, the same as for the
  drafts: no new scope. The reading tools answer a read-only connection.
- **Refusals**: a `MetadataException` becomes the tool's error, its text translated
  (`MessageTranslator`), as the admin pages show it; the roles' `\InvalidArgumentException` as
  is.
- **Names, not ids** (`McpNavigation`): a section by name, an item by what it opens,
  `object:<object>`, `form:<form>`, `view:<object>/<grid view>` (a target is in the navigation
  once at most, so it names its item too).
- **Roles** (`McpRoles`, `save_role`): the record permissions only, by object, the objects not
  named and every other permission kept; a role changed only if `RoleEditability` allows it (so
  never `ROLE_SUPER_ADMIN`), a permission given only if the caller holds it with no condition
  (`RecordPoliciesInterface::holdsUnconditionally()`), as the roles page offers it. Its
  conditions, the roles it includes and the assignments stay with the admin pages.
- **Hints**: the create and add tools are not destructive; the update, save, archive, delete,
  `change_navigation` and `save_role` tools are (what they replace or take is gone).
- **Not done**: purging, renaming, translations, the search settings, unique sets, a field's
  conditions; the roles' other permissions and hierarchy. The admin pages make them.

## Phase 4 as delivered

The assistant in the application, a module of its own (`Assistant`), documented in
[docs/assistant.md](../assistant.md).

- **The model**: `anthropic-ai/sdk` (stable), `claude-opus-5-5` (`app.assistant.model`) on the
  beta Messages endpoint, streamed, thinking left to the model's default (adaptive; it cannot be
  turned off), `fallbacks: "default"` with `server-side-fallback-2026-07-01` for refusals, the
  prompt cached (`cache_control` on the request). The transport is Symfony's `Psr18Client`
  (120 s idle, 600 s in all). `AnthropicClaude` behind `ClaudeModel`; the tests use
  `Tests\Support\ScriptedClaude`.
- **The tools**: every `McpTool`, called in-process (`AssistantTools`), their arguments checked
  by `McpArguments` (moved to `Shared\Mcp`). Who calls is `Shared\Mcp\McpCallers::current()`, a
  `McpCaller` {writes, changesModel, owner, assistant, ref, label}: an `ApiCaller`'s values over
  `/mcp`, and inside `asAssistant()` the member signed in, who may write and change the model as
  far as their permissions go. The tools that took `ApiCaller` or `Security` now ask it.
- **The loop** (`AssistantLoop`, our own, not the SDK's runner): up to `app.assistant.max_steps`
  (25) requests per message. A reply whose calls are all read-only runs them and goes on; any
  other call stops the loop with every call of the reply waiting (`pending`), for one Allow or
  Decline; a declined call is answered with an error result saying it did not run; a new
  message declines what waits. The history is append-only, the assistant's content kept as the
  API gave it (thinking blocks included): stored as JSON (not JSONB, which reorders keys), empty
  objects kept (`ApiJson`). A refusal keeps nothing of the reply; `max_tokens` with calls
  answers them as cut off.
- **The page**: a button in the top bar and a panel (`data-turbo-permanent`), a Stimulus
  controller reading server-sent events (`EventStreamResponse`) from `POST`s with the CSRF token
  `assistant` in a header: `conversation`, `text` (the streamed text), `reply` (the reply as
  HTML: CommonMark with HTML escaped, images shown as their alternative text, never loaded, and
  links kept only to the workspace (a path, or its host over http(s); `WorkspaceLinkRenderer`),
  any other shown as its text, so that an injected address cannot carry data away), `tool`, `confirm`, `notice`,
  `done`. One answer at a time per conversation (`symfony/lock`, `LOCK_DSN`; 409 otherwise).
- **Who**: off per workspace (setting `assistant.enabled`, `/admin/settings/assistant`, for
  `admin.settings`; refused without a key), the permission `assistant.use`, a member signed in
  (never an API bearer). Off: 404; without the permission: 403.
- **The budget**: `assistant_tokens_per_month` per plan, every token counted (input, cache
  reads and writes, output), per workspace and day in `core.assistant_usage`, summed for the
  month; checked before each request.
- **Conversations**: `core.assistant_conversation`, per workspace and member, 50 kept
  (`app.assistant.conversations_per_member`), the title from the first message; gone with the
  account (`ForgetDeletedAccountConversations`, in every workspace); kept by a reset, with the
  usage. Migration `Version20261222100000`, row-level security on both tables.
- **History**: path `assistant` (`RecordActivityPath::Assistant`), label `Claude`, reference the
  conversation.
- **Not done**: a conversation shared or shown to an admin; attachments; the panel on the
  console's pages; a choice of model per workspace.
