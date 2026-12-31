# Architecture

Symfony 8.1, PostgreSQL 17, server-rendered (Twig, Symfony UX Turbo and Stimulus). The grid comes
from `fedale/gridview-bundle`, the runtime settings from `fedale/setting-bundle`.

## Schemas

| Schema | Holds | Managed by |
|---|---|---|
| `core` | The workspace registry (`core.workspace`) and who may sign in to each workspace (`core.workspace_membership`); object, field, view and form definitions, the schema change log, users and profiles, the metadata of stored files (`core.file`), the packages installed (`core.package_installation`) and the ids of items in packages (`core.package_item`), the workflows, their versions and their runs (`core.workflow*`), the settings of `fedale/setting-bundle`, `doctrine_migration_versions` | Doctrine ORM and migrations |
| `data_<id>`, a workspace's data schema (`<id>`: the last 12 digits of the workspace's id) | One table per object, `c_<object>`, holding the records, and one link table per many-to-many field or list of files, `l_<object>__<field>` | The Schema module, from the workspace's metadata |
| | Next to them, the workspace's roles, permissions and assignments (the tables of `fedale/rbac-bundle`, `auth_*`), its record policies (`auth_record_policy`), which roles are portal roles (`auth_role_audience`) and its [portal](portal.md)'s identities (`portal_object`, `portal_login_field`, `portal_identity`, `portal_password_link`, `portal_signup`) | Created with the workspace |

Every session's `search_path` starts with `core`, so the tables whose mapping names no schema
(Doctrine's migration table, the settings) are found there; then comes the current workspace's
data schema, where `fedale/rbac-bundle` finds its tables unqualified (the record tables are always
named with their schema); then `public`, which holds
no table, only the `pg_trgm` extension. The application sets the path itself (see "Workspaces")
because `DATABASE_URL` can't: `pdo_pgsql` ignores the libpq `options` parameter, and the Symfony
CLI replaces the URL with the one from the Docker container.

Records are read and written with DBAL, never as ORM entities: their tables do not exist when the
code is written.

### Workspaces

The installation serves **workspaces**, each with its own model, records, roles and files, created
and managed with the [`workspace:*` commands](console.md#workspaces); the [Workspaces](workspaces.md)
guide says how to use and deploy them. Under the hood (see also
[the plan](internal/multi-tenancy-plan.md)):

- `core.workspace` registers them: a slug, a name, a `number` (for `fedale/setting-bundle`, whose
  tenant ids are integers), its data schema, and a status (`active` or `suspended`). The
  installation's first workspace is `default`. The schema is named after the id, not the slug:
  `workspace:list` tells which is whose.
- The core tables whose rows belong to a workspace (the definitions, the schema change log, the
  files, the packages: `WorkspaceScope::TABLES`) carry a `workspace_id`. Unique names are unique per
  workspace: two workspaces may both have an `account` object.
- **The current workspace is a setting of the PostgreSQL session**, `app.workspace_id`, with the
  `search_path` that goes with it (`WorkspaceSessionSql`). `WorkspaceSwitcher` sets both, and forgets
  what the previous workspace left in memory: the ORM's entities and, through `WorkspaceSwitched`,
  the metadata snapshot, the translations, the revision. `CurrentWorkspace` reads the session, so
  PHP and SQL can't disagree.
- **A request** is for the workspace its host names, `<slug>.<base host>` (`HostWorkspaceListener`,
  above the firewall): `acme.example.com`, or `acme.localhost` in development, which browsers
  resolve to 127.0.0.1 without any DNS. The base host itself, and any other host, is the
  default workspace's. An unknown or suspended workspace is a 404.
- **The system console** answers on `console.<base host>` (`app.workspace.console_label`),
  in the system session, for the system admins only; its paths (`/console…`) answer nowhere
  else. See [Workspaces](workspaces.md#the-system-console).
- **A command** of the application or of a `fedale/*` bundle is for the workspace of its global
  `--workspace=<slug>` option, the default workspace without it (`ConsoleWorkspaceListener`). The other
  commands (Doctrine's, the migrations, `cache:clear`) and the `workspace:*` commands run in the
  system session, unless `--workspace` names a workspace.
- **Without a workspace** (the system session), the ORM reads no workspace's rows, and an insert
  fails on `NOT NULL`. A trigger fills in `workspace_id` on insert from the session (no model maps
  the column), the ORM's `workspace` filter adds it to every read, and the DBAL queries on these
  tables add it themselves.
- Doctrine's filters apply to SELECTs only. A DQL `UPDATE` or `DELETE` on these tables would
  reach every workspace's rows: write it in SQL with `WorkspaceScope::CURRENT`, as
  `DoctrineTranslationRepository` does.
- **Row-level security** is the safety net under those filters: a policy on each of these tables
  lets a session with a workspace see and write that workspace's rows only,
  a session without a workspace none, and the system session every workspace's. The system's is
  an explicit mark, `app.system = 'on'`, set by `WorkspaceSwitcher::system()` for the
  migrations and the workspace commands, and remembered for a connection opened later
  (`WorkspaceSessionState`): a session that lost its workspace sees nothing, not everything. The policies apply
  to the owner of the tables too (`FORCE`), but **not to a superuser or a role with
  `BYPASSRLS`**: connect the application as an ordinary role in production. The Docker database
  of development connects as a superuser, so there the filters work alone; the tests check the
  policies under a role of their own.
- **Rows offered to every workspace**: `package_source` (`WorkspaceScope::SHARED`) may have no
  workspace, an index the system admin offers to all (`system:package:repo`, as the system). The
  `workspace` filter and the policies let every workspace read such a row, and none write it.
- **The system's rows**: the system admin's workflows and their runs (`WorkspaceScope::SYSTEM_OWNED`:
  `workflow`, `workflow_version`, `workflow_run`, `workflow_run_step`) have no workspace. The
  filter reads them in the system session only (`workspace_id IS NOT DISTINCT FROM` the current
  one), and the policies let no workspace see them.
- `CurrentWorkspace` gives the workspace's id and data schema to the code that names record tables
  (the Schema and Record modules).
- **Users are global**, with their profile; a membership (`core.workspace_membership`, the
  system's, without row-level security) lets them sign in to a workspace. `UserProvider` finds
  only the members of the request's workspace, at sign-in and on every request; the
  `SecurityUser` it loads holds that workspace, so the session and the remember-me cookie are bound
  to it (see [Users and workspaces](access.md#users-and-workspaces)).
- `fedale/rbac-bundle` (1.2) is told the current workspace by `RbacWorkspaceContext`
  (`tenancy.context` in `fedale_rbac.yaml`): its cache keeps each workspace's roles and permissions
  under a key of their own (`fedale_rbac.items.<workspace id>`, in the `rbac.cache` pool: files, or
  the Redis of `SHARED_CACHE_DSN`, `CacheAdapterFactory`), and so
  do its graphs in memory. `CommittedRbacManager`, around its write API, clears that cache again once the
  transaction is over: until the commit, another request may have cached the roles as they were. It needs nothing else, since each workspace has its own tables: every
  assignment stays in the bundle's `global` tenant (`auth_assignment.tenant_id`, its default),
  and `scoped_assignments`, for tables shared by every workspace, stays off. A session with no
  workspace is `global` to the bundle, and nobody has a permission there: `WorkspaceItemStorage`,
  `WorkspaceAssignmentStorage` and `WorkspaceRuleStorage`, in front of the bundle's reads, answer
  "none" without looking for a table, since only the workspaces have them. (A system admin's
  `ROLE_SYSTEM_ADMIN` comes from the user's flag, not from here.)
- `DeclareWorkspaceSchemaListener` brings the schema tools in line (the unmapped column, the roles'
  tables, the workspaces' schemas), so `migrations:diff` stays empty.

The settings: `WORKSPACE_BASE_HOST` (default `localhost`) and `WORKSPACE_DEFAULT` (default `default`;
empty: every request must name its workspace, and the commands run without one unless they name it).
`app.workspace.fallback` is the workspace every new connection starts in, before a request or a command
selects one: empty, except in the tests, which have neither.

The bytes of stored files are in neither schema: they are in the `record_files` storage of
`league/flysystem-bundle` (`config/packages/flysystem.yaml`), on the local disk, and in memory in
the tests. The directory is the `RECORD_FILES_DIR` environment variable, `var/storage/files` of
the project when it's not set. The profile photos of the accounts, global like them, are in a
storage of their own, `account_photos` (`ACCOUNT_PHOTOS_DIR`, `var/storage/photos` by default):
`<user id>/<version>-<large|small>.webp`. The files of the workspaces' branding are in a third,
`workspace_branding` (`BRANDING_DIR`, `var/storage/branding` by default):
`<workspace id>/<kind>-<hash>.<ext>`, served to anyone by `BrandingController` (see
[Branding](settings.md#branding)). Back them all up.

Each workspace has a directory of its own there, named after its id (`StorageKeys`):
`<workspace id>/<aa>/<SHA-256>` for the contents, `<workspace id>/thumbnails/<size>/<SHA-256>.<format>`
for the thumbnails. The same bytes are stored once per workspace, never shared between workspaces, so
no workspace learns what another stores, the GC of one workspace looks at its own directory and rows
only, and `workspace:delete` deletes the directory with the workspace. Each row of `core.file` keeps the
key it was stored under: the files stored before workspaces had directories, at the root of the
storage (`<aa>/<SHA-256>`), stay readable until
[`workspace:files:move`](console.md#workspacefilesmove) moves them, once.

In production, set `RECORD_FILES_DIR` to a directory that outlives the deploys, such as
`/srv/metadata-driven/files`: a deploy that builds each release in a directory of its own (or a
new container image) would otherwise leave the files behind. The web server's user needs to write
there. Back it up together with the database: a row of `core.file` without its bytes is a file
that can't be downloaded, and bytes without a row are deleted by
[`metadata:files:gc`](console.md#metadatafilesgc). Another Flysystem adapter (S3 or compatible)
would be a change of `config/packages/flysystem.yaml` only.

## Modules

Code lives in `src/Module/<Module>/`, each module split into the same layers:

| Layer | Holds | May use |
|---|---|---|
| `Contract` | The module's public API: interfaces, readonly DTOs, events, exceptions | Shared |
| `Domain` | Models and rules, free of the framework | Contract, Shared |
| `Application` | Use cases (command handlers), services | Domain, Contract, Shared, framework |
| `Infrastructure` | Doctrine mappings, DBAL, cache | everything above |
| `UI` | Controllers, forms, console commands, Twig | Application, Domain, Contract, Shared, framework |

A module only sees the `Contract` of the other modules. Two Deptrac rulesets enforce both rules
(`make deptrac`): `deptrac.layers.yaml` and `deptrac.modules.yaml`.

The package format is a library of its own, `fedale/metadata-driven-package-format`
(`Fedale\PackageFormat`, a repository of the same name, required from Packagist; until 1.2
`fedale/metadata-driven-package-format`): documents, JSON
Schemas, the field type catalog, the structural checks, packages as directories and as
`.tar.gz` archives, signed indexes. The `Package` module is its only user in the app; the
package catalog uses it too (see [Packages](packages.md)). It depends on `symfony/yaml` and
`opis/json-schema` only, and has its own tests (`composer qa` in its repository).

| Module | Responsibility | Depends on (contracts) |
|---|---|---|
| Metadata | Object, field, view and form definitions, their translations, the cached registry and its localized variant, the `metadata:*` commands | — |
| FieldType | The field types: settings, columns, conversion, constraints, widgets | Metadata |
| Schema | Turns definitions into DDL: tables, indexes, foreign keys, trigram and unique-together indexes; `schema:sync` | Metadata, FieldType, Search |
| Validation | One validator for every record write, built from the metadata | Metadata, FieldType |
| Search | Search handlers and the search configuration of objects | Metadata, FieldType |
| Record | Record storage, the write pipeline, delete rules, lookups, the grid source, record forms (with their view layout), forms and their pages, the download of the files of the records (`/files/{id}`), CSV imports (`record:import`, the wizard, the background imports in `core.record_import`); the read scopes of the record policies on every read path (`RecordScopeSql`); the REST API's model, records read and written, files and OpenAPI document (`/api/v1/objects…`, `/api/v1/files/{id}`, `/api/v1/openapi.json`) | Metadata, FieldType, Validation, Search, Access, File, User, Notification, Preference, Block |
| Dashboard | The dashboards (see [Dashboards](dashboards.md)): their YAML (`core.dashboard`), checked against the objects and the roles; their pages (`/dashboards`, `/d/<name>`, a Turbo Frame for each tile) and `/admin/dashboards`; the members' own (`core.personal_dashboard`, `/dashboards/mine`), shared with members and roles (`core.personal_dashboard_share`), whose editor is the same services on `ReadableMetadata`, the model as far as one may read it (`config/services.yaml`); the tiles read through `RecordFinderInterface` with the reader's rights and written by `RecordTextsInterface`; archiving refused and renames followed (`MetadataDependentInterface`, `RoleRenamed`); the dashboards a section of the navigation may list and the texts one translates, given to Metadata (`NavigationTargetsInterface`, `TranslatableTextsInterface`); read and written by the other modules through `WorkspaceDashboardsInterface`; the dashboard tools of the MCP server (`UI/Mcp`) | Metadata, Record, Access, User, Notification, Preference, Rule, Block |
| Block | The blocks around the pages (see [Blocks](#blocks)): the menus the other modules hand over (`BlockProviderInterface`, `MenuExtensionInterface`), the layouts, chosen by the workspace (`core.block_layout`, `/admin/blocks`, `blocks:reset`), what each reader sees of them (`Regions`), the blocks a workspace makes for itself (`core.block`, `WorkspaceBlocks`), whose items open what the modules offer (`BlockTargetsInterface`); read and written by the packages through `PackagedBlocksInterface` | Metadata, Access |
| Admin | The no-code builder at `/admin`, on `MetadataManagerInterface` | Metadata, FieldType, Schema, Dashboard, Block |
| User | Users and their profiles (with their language and theme, resolved through Preference), sign-in (Symfony Security), `user:create`; `ActingUserInterface`, work done as a user where no one is signed in (the worker) | Preference |
| Access | The permissions of objects and admin, checked through `fedale/rbac-bundle`; `access:sync`; the record policies (conditions a role puts on an action, `auth_record_policy` in the data schema), stored and edited; the record scopes of whoever acts (`RecordScopeInterface`), applied by the Record module on reads (`FieldAccess::scope()`) and writes (`RecordWritePolicies`) | Metadata, Rule |
| Package | Packages: the export of objects, views, forms, workflows, roles, dashboards, blocks, the navigation and translations (`metadata:package:export`), their validation (`metadata:package:validate`), their install and their upgrades through `MetadataManagerInterface` in one transaction (`metadata:package:install`, `metadata:package:upgrade`, `metadata:package:list`), their uninstall (`metadata:package:uninstall`), their sample records, loaded later or removed (`metadata:package:samples:load`, `metadata:package:samples:remove`), the installations (`core.package_installation`), the ids items keep in a package (`core.package_item`), the indexes looked into (`core.package_source`), downloads over https (`symfony/http-client`) checked against their checksum and signature; the admin pages at `/admin/packages`; the records of seeds, through the record pipeline; built on `Fedale\PackageFormat` | Metadata, Record, FieldType, File, Access, Dashboard |
| File | Stored files: their bytes in the `record_files` Flysystem storage, keyed by their SHA-256 (the same bytes are stored once), their metadata in `core.file`, the type detected from the content; their thumbnails (`imagine/imagine`, GD); the GC, `metadata:files:gc`, which finds the references in the foreign keys to `core.file` (no other module needed); `FileStorageInterface`, `ThumbnailerInterface` | — |
| Workflow | Record workflows: their definitions and versions (`core.workflow*`), the engine listening to the Record module's events, the runs, `/admin/workflows`, `workflow:runs:gc` (see [Workflows](workflows.md)) | Metadata, Record, Access |
| Api | The REST API's door: the workspace's API keys (`core.api_key`, `/admin/api-keys`, `api:key:*`) and the members' personal tokens (`/account/api-tokens`), the `api` firewall and its users (a key's acting as its role, a token's as its member, within its scope, and in the messages only if chosen: `ApiTokenScope`), problem details for every `/api/` error, the rate limit, `/api/v1/me`; the key as a principal of the access checks (`PrincipalRolesInterface`), for the workflows its writes trigger; the OAuth 2 applications, the members' and the portals' (`ApiPortalUser`, acting as a portal user) (see [The REST API](api.md)) | Access, User, Portal |
| Rule | Rules on fields and variables, knowing nothing of records or permissions: the model and its JSON (`RuleJson`, groups of all/any, comparisons on a field or a variable such as `$CURRENT_USER.roles`), validation against a schema the consumer gives, the variables of tagged providers (`NOW`, `TODAY`; `CURRENT_USER`, `.email` from User, `.roles` from Access, `MY_RECORD.<object>` from Portal; asked on each call, since a provider's list may depend on the workspace), a PHP evaluator and a PostgreSQL compiler selecting the same rows, a sentence for people; in its UI the form field `RuleType` (a visual editor over the rule's JSON, `rule_builder_controller.js`) and `POST /rule/describe`. First consumer: the record policies of Access, edited on a role's grid (see [the plan](internal/conditional-permissions-plan.md)) | — |
| Preference | The theme, the language and the formats of a workspace and of the system, as scoped settings of `fedale/setting-bundle` (`app.preferences`), and the chain that resolves them with an account's choice (`PreferencesInterface`; the account's through the `AccountPreferencesInterface` port, implemented by User); the formats of a request or of an email's recipient (`FormatsInterface`, the `Formats` value object, the `md_date`/`md_time`/`md_datetime`/`md_number` Twig filters); a workspace's branding (`app.branding`, `BrandingInterface`, its files in the `workspace_branding` storage, `/branding/…`, `md_branding()`); `/admin/settings`, `/console/settings`, `preferences:*`, `branding:*`; every stored setting of the bundle, through its administration services (`SettingsAdministration`, `/console/settings/stored`, `setting:*`) (see [Settings](settings.md)) | Access |
| Messaging | The messages between members (see [Messages](messages.md)): conversations and groups (`core.conversation`, `core.conversation_participant`, `core.message`, `core.message_reaction`), read by their participants only (`Conversations`), their pages (`/messages`), the top bar's icon, the notice of what stays unread (`NotifyUnread`, on the queue) and of a mention (`NotifyMentions`), what a message names with `@` (`ReferenceProviderInterface`, implemented by Record, Dashboard and Workflow), their endpoints (`/api/v1/conversations`, `/api/v1/messages`) and their part of the OpenAPI document (`OpenApiPathsInterface`, a port of `Shared/Api`), their MCP tools, and what a workflow's `send_message` step sends (`WorkflowMessagesInterface`) | Access, User, Notification, Realtime |
| Realtime | What tells the open pages that something changed (see [Real time](#real-time)): `RealtimeInterface`, sent to the Mercure hub once the request or the queued message has ended; the subscription of a page (`/realtime`). It knows nothing of what it signals | — |
| Assistant | The assistant in the application (see [The assistant](assistant.md)): the panel and its `/assistant/conversations…` endpoints (server-sent events), the loop over the installation's model (behind `ChatModel`, from `ASSISTANT_DSN`: the Claude API through `anthropic-ai/sdk`, or OpenAI's Chat Completions protocol over HttpClient) calling the MCP tools in-process as the member, the confirmations, the conversations (`core.assistant_conversation`), the month's tokens per plan (`core.assistant_usage`), `/admin/settings/assistant` | Access, User |

Modules that must react to another one without depending on it go through **ports**: the
consumer defines an interface in its own `Contract`, the provider implements it. For example
Metadata validates field settings through `FieldTypeCatalogInterface`, implemented by FieldType;
Validation checks unique values through `UniqueValueCheckerInterface`, implemented by Record;
Metadata counts the records breaking a new set unique together through
`DuplicateRecordsInterface`, and asks whether the records follow a field's new rule through
`FieldRuleRecordsInterface`, implemented by Record too; a field is kept unique by the modules
finding a record by it (Portal, Workflow) through `UniqueFieldDependentInterface`.

`MetadataRegistryInterface` has two implementations. The default one serves the metadata as
written; the pages and the validation of the records get the one in the user's language with
`#[Target('localizedMetadata')]` (see [Languages](i18n.md#under-the-hood)).

## From a definition to a table

```
metadata:field:create pet owner relation …
  └─ CreateFieldHandler (Metadata)                 ┐
       ├─ settings validated by the field type     │
       ├─ definition saved in core.metadata_field  │ one PostgreSQL
       │    └─ trigger: metadata revision + 1      │ transaction
       └─ FieldDefinitionCreated (event)           │
            └─ SchemaSynchronizer (Schema)         │
                 └─ ALTER TABLE data_<id>.c_pet …  ┘
  └─ MetadataChanged (after commit) → the local metadata cache is dropped
```

Inside a transaction the registry reads the definitions from the database, so the schema sync sees
the uncommitted change; the cache is only refreshed once the change is committed. It keeps what it
read in memory, until the revision the transaction sees changes: installing a package writes its
records, thousands for some, in one transaction, and each reads the metadata several times. The
revision itself is asked once per record there (`StableMetadataInterface`, Metadata contract).

The cache keys of the metadata (the snapshot of the objects, the forms, the
translations) carry the **metadata revision** and the **instance's id**, the current workspace's
row of `core.metadata_state`, read once per request (`MetadataRevision`). Triggers on the
metadata tables bump the revision of the workspace whose rows changed, in the transaction of every
write, whatever makes it (the admin, the console, a package, a migration), so:

- a change made on one server reaches every server at its next request, whatever cache each one
  keeps (the filesystem by default): their keys have changed;
- two databases never share cached metadata, even behind one cache (a shared Redis, a checkout
  pointed at another database). A copy of a database (`pg_dump` and restore) keeps the instance's
  id: give the copy a cache of its own, or a new id (`UPDATE core.metadata_state SET instance =
  gen_random_uuid()`);
- two workspaces never share cached metadata either: each has an instance id of its own, and a
  change to one workspace's metadata leaves the other workspaces' keys alone.

`MetadataChanged` still drops the cache of the server that made the change, early; elsewhere the
stale items expire after a day. `core.metadata_state` is kept out of the ORM mapping
(`schema_filter` in `config/packages/doctrine.yaml`): the triggers own it.

A field is one column of its object's table, with one exception: a `many_to_many` field has no
column, its links live in a link table of its own. `FieldDefinitionDto::storesColumn()` tells them
apart: every module reading or writing columns (the table factory, the record store, the grid,
the validation) leaves the fields that answer false out of its column lists, and the record store
and the grid source read and write their links through `LinkSource` (`RecordTable::links()`), the
one description of where the links are: the field's link table, or the table of the junction
object it goes through (`through`), whose live records are the links. The Schema module builds the
link tables with their object's table, and renames and drops them with the field or the object;
a field going through a junction object has none.

An object's key (`KeyType`, Metadata contract: `uuid` or `integer`) is the type of its `id`
column, and of every column holding one of its ids: relations pointing at it, link tables. Ids
travel as strings whatever the type, written one way (`KeyType::normalize()`: a UUID in lower
case, an integer without leading zeros); anything read from the database goes through
`KeyType::fromDatabase()`, since the driver returns an integer key as a PHP int. An id is checked
against its object's key before it reaches a query (a wrong one would fail the query, and the
transaction with it): the record manager, the reference and unique checks, the lookups and the
grid filters do it; the field types `relation` and `many_to_many` cannot (they do not know the
target), and the record module's denormalizer checks their values instead. Outside the record
tables, a column holding a record id of any object is `TEXT` (`core.workflow_run.record_id`):
**a new one is `TEXT` too**.

A rename goes the same way: `RenameObjectHandler` / `RenameFieldHandler` save the definitions,
rewrite the views and forms naming the old name (compiled again against the renamed
definitions, which the registry reads from the database), then dispatch `ObjectDefinitionRenamed`
/ `FieldDefinitionRenamed`; the Schema module renames the table, columns, indexes and constraints,
the Access module the permissions. See [Renaming and archiving](lifecycle.md).

## A record write

```
RecordInput (raw values: form, API)
  → denormalization by each field type (strings to dates, numbers, ids)
  → MetadataRecordValidator (Symfony constraints from the field types, required, unique, references)
  → conversion to the stored form by each field type (a password becomes its hash)
  → RecordStore (DBAL, every identifier quoted): the columns, then the links of the
    many-to-many fields, in one transaction
  → RecordOutput (typed values; a many-to-many field holds the linked ids)
```

Forms carry no validation of their own: they only convert input, so every rule lives once, in the
metadata.

Every write raises two events (`App\Module\Record\Contract\Event`): `RecordWriting`, before it
and in its transaction, whose listeners may change the raw values (validated afterwards) or refuse
the write; `RecordWritten`, once the outermost transaction committed
(`TransactionRunner::whenDone()`), one per record, never for what was rolled back. The Workflow
module listens; `RecordEventScopeInterface` silences them (a package's seeds) or stamps them with
the workflow run they come from.

## Real time

An open page learns that something of its reader's changed from a [Mercure](https://mercure.rocks) hub, in the web server
of the Docker image (see [Deploying](deployment.md#real-time)). **Nothing depends on it**: without a hub, or with one that is
down, the pages ask by themselves, as they did before it.

```
Conversations::send()                             the messages' and the bell's controllers
  └─ RealtimeInterface::signal(members, kind, ids)      ask the application for what changed
       └─ kept until the work has ended                              ▲
            └─ POST to the hub ──► EventSource (assets/realtime.js) ──► "realtime:signal"
```

- **A signal says what to ask for, never what it is**: `{"kind":"conversation","id":…,"revision":…}`, or
  `{"kind":"notification"}`. The page asks the application, which checks its reader as at any request. A new kind keeps to
  this: ids only.
- **Sent after the response** (`kernel.terminate`, the end of a command or of a queued message), not through the queue, where
  a long import would hold it. A hub that doesn't answer within two seconds is given up; the error goes to the log.
- **One topic for each member in each workspace**, `/workspaces/<id>/members/<user>`. Every signal is private: it reaches those whose
  token names the topic, and `/realtime` makes one for the reader's own topic only, for an hour, in a cookie the scripts
  of the page can't read. Signals go to those who are in the conversation at that moment, so an old connection learns
  nothing of what its reader has left.
- **One connection for a tab**, kept across the Turbo visits, closed a minute after the tab is hidden and opened again when it is
  looked at. Whatever was signalled meanwhile is lost, so on `realtime:open` each controller asks once.
- `symfony/mercure` is used without its bundle: one hub, one publisher and a token made on request leave it nothing to
  configure, and its recipe would write in `.env`.

## Styles

The application follows the CSS grammar of fedale/gridview-bundle, whose stylesheet comes first
(`assets/styles/grid.scss`):

| Prefix | What | Where |
|---|---|---|
| `gv-` | Generic components: form rows, labels, controls and errors (the bundle's form theme, `gv_form_theme.html.twig`, set for every form in `config/packages/twig.yaml`), the required marker and note, buttons (`gv-btn`), the switch, the segmented choice, the password meter and eye, repeatable rows (`gv-collection`) | fedale/gridview-bundle: `_forms.scss` and its Stimulus controllers, see its guide `19_form-components.md` |
| `md-` | Components of this application only: page layout (top bar, content, sidebar, footer), flash messages, admin, form sections, view layouts | `assets/styles/app.css` |

Both follow `block__element--modifier`, and every colour and size comes from the bundle's
`--gv-*` design tokens, defined on `<body data-gv-scope>`: the grid's theme, its dark mode and its
Bootstrap or Tailwind presets apply to the whole page. A component useful to any form belongs in
the bundle; one that exists because of the metadata stays here, with the `md-` prefix.

### Light and dark theme

The tokens are written once each, `light-dark(<light>, <dark>)`: the same green on neutrals
tinted towards it, the light palette mirroring the dark one. The `color-scheme` of `<html>` picks
the value: the device's (`light dark`) until a theme is forced: `data-gv-theme="light|dark"`
on `<html>`, read by `app.css` and by the bundle's stylesheet for its own tokens. The choosers
use the `theme-toggle` Stimulus controller: signed in, **Light / Dark / Device** in the account
menu under the avatar (`templates/account/_menu.html.twig`, its `choose` action) and the cards of
**My account** > **Preferences** > **Theme** (its `pick` action); before signing in, a light /
dark toggle at the end of the top bar, or in the top right corner of the sign-in page, which has
no top bar (`templates/theme/_toggle.html.twig`, its `toggle` action).

The theme of a page is resolved along the chain of [Settings](settings.md): the account's, else
the workspace's, else the system's, else the device's (`md_theme()`, `AccountTheme`, on
`PreferencesInterface`). Where the account's choice is kept:

- **In the profile** (`core.app_user_profile.theme`: `light`, `dark`, `auto`, or null to
  inherit), next to the language (`locale`) and the notifications choice (`notify_by_email`): the
  account's preferences, the same in every browser and every workspace. The account menu saves
  it in the background (`POST /account/theme`, `""` to inherit); **My account** > **Preferences**
  > **Theme** sets it too, in the background as well. `SecurityUser` carries it, reloaded on every
  request, like the language.
- **In the browser**, the `md_theme` cookie (a year, `light`, `dark` or `auto`): for the pages
  before signing in (the sign-in page, the forgotten password), where there's no profile to read;
  it comes before the workspace's theme there. The toggle and the menu write it; so does the
  account page, which removes it when the account goes back to inheriting.

`base.html.twig` sets the attribute in the page it sends, so a forced theme shows from the first
paint, without a flash of the other one.

### Page layout

Two layouts, one template each; a page picks one with `{% extends %}`:

| Template | Layout | Used by |
|---|---|---|
| `base.html.twig` | Header (`header` block, the top bar), content (`body` block), footer (`footer` block) | The pages before signing in, the portals, the console |
| `base_sidebar.html.twig` | Header, a sidebar next to the content (what the page adds in its `sidebar` block, then the [blocks](#blocks)), footer | Every page of a workspace, once signed in: the Records pages, grids, records, forms, imports, dashboards, messages, notifications, **My account** (`account/_layout.html.twig`) and the admin (`admin/_layout.html.twig`, `admin/object/_layout.html.twig`); a workspace's page on the console |

- **Width**: the content is centred and no wider than `--md-layout-max-width` (80rem, 1280px);
  below it, the layout follows the window. The header and the footer span the window, their
  contents aligned with the content. A page showing a [board](views.md#the-board) takes the whole
  window, whatever the workspace's width, so that as many lanes as fit are in view.
- **Wide content**: content wider than the layout (a grid with many columns, a wide table)
  scrolls sideways inside the content area (`.md-page`, `overflow-x: auto`); the page itself
  never does. Being a scroll container, the content clips what sticks out of it: the
  autocompletes' dropdowns (UX Autocomplete) hang on the `<body>` for that (`assets/app.js`),
  except inside a `<dialog>`.
- **Form sheets** (`.md-sheet`: a record, a form, the view of one): as wide as the content, under a
  header that stays in view as the page scrolls (from 40rem up; on a phone it scrolls away). For that
  their page is no scroll container: what is too wide in one must scroll in a box of its own. A
  record without a layout has its fields on two columns from 64rem up, in their order; the long
  texts, the files and the repeatable rows take both. The groups (`<fieldset>`) of a
  [layout](views.md#writing-a-layout) have a title and a line, no box.
- **Height**: the page is at least as tall as the window, the content taking the height left, so
  the footer stays at the bottom of a short page. The header is `--md-header-height` (4rem) tall
  at least.
- **Header on a narrow screen**: below 48rem it is one row, whose menu button, before the brand,
  unfolds the header's [blocks](#blocks), the workspaces and the sidebar's blocks
  (`topbar_menu_controller.js`; Esc folds them; no button when there are none); the assistant, the
  bell and the avatar stay in the row. The block of the shortcuts is left out while the sidebar has
  Records and Manage, which hold the same links. Without JavaScript the header's links show,
  wrapped, and the sidebar's blocks have a **Menu** button of their own.
- **Fields on a touch screen** (`pointer: coarse`): text fields, selects and text areas are at
  least 16px, whatever their component says: Safari on iOS zooms in on a smaller one.
- **Sidebar**: `--md-sidebar-width` (14rem) wide, it stays in view as the page scrolls (and
  scrolls on its own when taller than the window); below 48rem it goes above the content. It holds
  the same [blocks](#blocks) on every page: the menu of the records (**Objects**, **Forms**,
  **Views**, **Dashboards**, each with how many it holds), then **Manage**, the admin's sections. On
  a narrow screen the header's menu button unfolds them. The console has none: there, a sidebar
  with nothing in it is hidden.
- **What a page adds to the sidebar**: whatever it writes in the `sidebar` block goes over the
  blocks, as the account's pages and an object's admin pages do: these pages have no other links. A
  `md-side-nav--page` menu, with a title, looks like the blocks' own:

  ```twig
  {% extends 'base_sidebar.html.twig' %}

  {% block sidebar %}
      <nav class="md-side-nav md-side-nav--page" aria-label="{{ 'my.menu'|trans }}">
          <p class="md-side-nav__title">{{ 'my.menu'|trans }}</p>
          <a class="md-side-nav__item" href="{{ path('my_route') }}">
              <span class="md-side-nav__label">{{ 'my.entry'|trans }}</span>
          </a>
      </nav>
  {% endblock %}
  ```

  A page shown inside a frame of another leaves the sidebar out: `{% use '_bare.html.twig' %}`, or
  `base.html.twig` when the request has a `Turbo-Frame` header (`record/history.html.twig`).
- **Header links** (a workspace's, the `shortcuts` [block](#blocks), unless the admin chose others; the
  console has its own): **Manage** (the admin, `/admin`),
  **Records**, **Members**, **Workflows**, **Settings**, in this order, each shown to whoever
  holds its permission (`admin.metadata`; none for Records; `admin.members`, `admin.workflows`,
  `admin.settings`).
  Roles, History and API are in the sidebar, under **Manage**.
- **Footer**: `© <year>` and the workspace's name (the application's on the console and outside a
  workspace); the `footer_links` block adds a page's own links at its end, and whoever manages the
  model, or the console, sees the application's version after them ([Versions](releasing.md)). The
  sign-in page empties the header but keeps the footer.

The layout's sizes and colours are design tokens, as the grid's are: `--md-layout-*`,
`--md-content-*`, `--md-header-*`, `--md-sidebar-*` and `--md-footer-*`, defined at the top of
`assets/styles/app.css` (`:root [data-gv-scope]`) with their defaults. A stylesheet loaded after
it changes the layout by overriding them, for instance full width and a taller header:

```css
:root [data-gv-scope] {
    --md-layout-max-width: 100%;
    --md-header-height: 5rem;
    --md-header-bg: var(--gv-color-primary);
    --md-header-color: var(--gv-btn-primary-color);
}
```

Their colours default to the `--gv-*` tokens, so they follow the theme and the workspace's colour.
The breakpoint (48rem) is not a token: a media query cannot read a custom property. A workspace
chooses the maximum width and the header's height among presets (see
[Settings](settings.md#layout)): `base.html.twig` writes them on `<body>` (`style`), where they
take the place of the defaults, and of a stylesheet's overrides too.

### Blocks

What is around a page's content is made of **blocks**: menus and texts. A block belongs to no place: the
**layout** says in which **regions** each goes (`Region`: the header, the sidebar, over and under the
content, the footer), for every page or for an **area** (`Area`: Records, dashboards, Manage, My
account). The admin arranges it ([Blocks](admin.md#blocks--adminblocks)). A module hands over its own
blocks, and no template changes:

```php
final readonly class StockBlock implements BlockProviderInterface
{
    public function info(): BlockInfo
    {
        return new BlockInfo('stock', 'Stock');
    }

    public function items(PageContext $page): array
    {
        return [
            new MenuItem('Shelves', 'stock_index', current: Current::when($page->isUnder('stock_'), $page->is('stock_index'))),
            new MenuItem('Suppliers', 'stock_suppliers', visibleTo: ['stock.suppliers']),
        ];
    }
}
```

- **Placing it**: the admin does, from `/admin/blocks/layout`; what a workspace that chose nothing
  has is `Layouts::STANDARD`. A layout is a list of names (`core.block_layout`; ids, for the workspace's own); in the sidebar's, `page`
  is the place of what the page itself adds: moved, never left out.
- **How it looks** depends on the region: a column in the sidebar (`block/menu.html.twig`), a row
  elsewhere (`block/bar.html.twig`: the links alone, a group being a link to its first page).
- **Who sees an item**: whoever holds one of the roles or permissions in `visibleTo`; everyone, without
  any. It only hides the link: the page behind it keeps its own checks. A group with no item left is
  not shown, nor is a block.
- **The current item** comes from the route (`PageContext`): `Page`, the page it opens, or `Under`, one
  of those under it. A block that folds (`BlockInfo::$folds`, as Manage) is open on its own pages.
- **Another module's menu**: `MenuExtensionInterface` adds items at its end, as the dashboards do in the
  records' menu, which doesn't know of them.
- **Icons** are SVG written as it is: from the code only (`Icon` has the shared ones).

The blocks are read on every page: keep `items()` cheap. The built-in ones: `records` (`RecordsBlock`,
Record), extended by Dashboard (`DashboardsInRecordsMenu`), `manage` (`ManageBlock`, Admin) and `shortcuts` (`ShortcutsBlock`, Admin), the
links of the top bar.

A workspace makes **blocks of its own** ([Your own blocks](admin.md#your-own-blocks)): a YAML in `core.block`,
read by `BlockYaml`, checked by `BlockCheck`, shown by `WorkspaceBlocks`, a menu as any other, a `TextBlock`
(`block/text.html.twig`, its Markdown through `BlockMarkdown`, which escapes its HTML) or a `TileBlock`
(`block/tile.html.twig`). `block/_block.html.twig` shows any of them.

- **What an item may open** comes from the modules, through `BlockTargetsInterface`: `RecordTargets` (objects,
  grid views, forms), `DashboardTargets`, `AdminTargets`. `names()` is everything, for the editor; `links()`
  only what whoever is signed in may open: **a target left out there is the only thing that hides it**. A
  module adds pages of its own there, by names that aren't its routes'.
- A layout has the **id** of a workspace's block, where a built-in one has its name: a block a later version
  adds never takes another's place.
- `NamesInBlocks` follows the renames, refuses the archiving of an object in use, and lists the texts to
  translate (`block.<name>.…`, an item's under what it opens).
- A block that can't be read is left out and logged: no page fails because of it.
- **A tile** comes from Dashboard, through `BlockTilesInterface`: null for whoever may not open the dashboard or read
  the records. Its content is the dashboard's own page (`dashboard_tile`), in a Turbo Frame of an id of its own
  (`block-tile-…`), which that page repeats. `DashboardNamesInterface` tells the blocks a dashboard or a tile
  changed name.
- **`{block:name}` tokens**: a text's are read from its HTML, where a paragraph has nothing else
  (`BlockMarkdown::parts()`), one level deep whatever is written; a form's layout has them checked by `PlacedBlocks`
  (Metadata, which knows the names through `LayoutBlocksInterface`) and replaced by `RecordFormLayout`, through
  `BlockRendererInterface`: in one pass with the fields, so that no value of a record is read for tokens, and never
  inside a tag, where a block's markup would open attributes to whoever writes its texts. `BlockUses` finds them.
- **The visual editor** (`block_editor_controller.js`, on the YAML through `assets/block/model.js`) shares its list and
  its preview with that of the grid views (`assets/editor/list_editor.js`). The preview, `POST /admin/blocks/preview`,
  checks what is written as saving does and saves nothing.
- **In a package** ([Packages](packages.md#blocks)): `BlockNames` turns what a definition names into ids and back.
  A form that places a block and a block that opens that form need each other: an install **reserves** the blocks
  first, with nothing in them, and gives them their definition once what they open is there.
- `DbalBlockRepository` and `DbalLayoutRepository` keep what they read, but not while a transaction that wrote is open:
  a trial of a package, rolled back, must leave nothing behind in the process.
- **Shown as a role**: `ActingRoleInterface` (Access) puts a token of that role in place for the work given to it, so
  each target answers with the checks of the real pages, not a copy of them. For reading only, and for whoever may
  administer: check that before calling it.

### Styles

A workspace's **style** (see [Settings](settings.md#branding)) re-skins every page: a palette and
a typeface, and for some styles the layout too. It is pure CSS on top of the design tokens:
`base.html.twig` writes the style's name on `<body data-md-style="…">` and `assets/styles/app.css`
keeps one block of token values per style. The templates don't change with the style.

`data-md-style` and the workspace's colour (`data-md-brand`, `--md-brand`) are on `<body>`, not
on `<html>`: a Turbo visit replaces the body with its attributes, but keeps the `<html>` it has
(only `lang` and `dir` follow), so a style just saved would only show after a full reload.
The light / dark theme has to stay on `<html>` (`data-gv-theme`: it sets the `color-scheme` of
the whole page, scrollbars and form controls included), so `<body>` repeats it in
`data-md-theme` and `assets/app.js` copies that onto `<html>` on `turbo:before-render`, before
the new page is drawn.

To add a style, for instance `harbor`:

1. Add a case to `App\Module\Preference\Contract\PageStyle`:

   ```php
   case Harbor = 'harbor';
   ```

   The setting's validation, the form's choices and `branding:set style` all read the enum. Also
   list the new value in the messages of `SetBrandingConsoleCommand`.

2. Add its label under `branding.style_choice` in **every** `translations/messages.<locale>.yaml`
   there is, however many languages the application has: the name, then what sets it apart. If
   you don't know a language, write the English label there for now. `MessageCatalogsTest` reads
   every catalog in the directory and fails when one misses a key of the English one.

   ```yaml
   style_choice:
       harbor: Harbor · navy, slab serif
   ```

3. Add its block of tokens to `app.css`, next to the other styles and **before** the brand's rule
   (same specificity, so a workspace's colour still replaces the style's accent). Copy a block
   that's already there and change its values: every token of the standard block, the
   `--md-font-*` ones included.

   ```css
   :root :is([data-gv-scope][data-md-style="harbor"], [data-md-style="harbor"] [data-gridview]) {
       --md-bg-dark: #121722;
       --md-font-sans: Rockwell, "Roboto Slab", "DejaVu Serif", serif;
       --md-font-heading: var(--md-font-sans);
       --gv-color-primary: light-dark(#1d3f72, #7ea6e0);
       --gv-color-bg: light-dark(#ffffff, #121722);
       /* … the rest of the tokens … */
   }
   ```

   Write **every colour as `light-dark(light, dark)`**: a style has a light and a dark version,
   and the theme (the account's, the workspace's or the system's) picks one. `StyleSheetTest`
   fails for a style with no block or with a colour that has no dark version. The fonts are system
   font stacks: list a few families and end with a generic one; nothing is downloaded.

4. To change the layout as well, add rules under "The styles' layouts" in `app.css`, scoped to
   the style (`:root [data-md-style="harbor"] .md-topbar { … }`; for the `<body>` itself,
   `.md-layout[data-md-style="harbor"]`). Rearrange with the grid (`grid-template-columns`,
   `grid-template-areas`, `grid-column`) and leave the HTML alone, so the reading order for the
   keyboard and screen readers stays the same. Wrap them in `@media (min-width: 48.01rem)`, so a
   narrow screen stacks the page as the standard style does. Studio (the header as a rail on the
   left) and Ledger (the sidebar on the right) are worked examples.

5. Document it in the style table of [Settings](settings.md#branding) and run
   `bin/phpunit tests/Unit/Module/Preference tests/Functional/Module/Preference`.

## The grid

`RecordGridFactory` builds one grid per object at runtime with `GridviewBuilderFactory`: one
column per field, with the filter and the rendering of its type, or the columns of a
[grid view](views.md#grid-views): labels, cell renderers (`CellRendererInterface`, registered by
name), virtual columns joining several fields. Rows come from
`DbalRecordGridSource`, a `GridDataSourceInterface`: the bundle parses filters, sort, search and
page from the request into a normalized `GridQuery`, and the source turns it into SQL, joining the
related tables to show the labels of relation fields.
