# Telaium

Telaium (the repository is `metadata-driven`) is a metadata-driven application in the style of Twenty CRM or Salesforce: objects and fields are
defined at runtime, and every object gets a real PostgreSQL table, with typed columns, unique
indexes, foreign keys and search indexes. Records are listed in a grid (filters, search, sort,
export) and edited in forms, both generated from the metadata.

Objects are defined from the admin UI at `/admin` or from the console.

## Guides

| Guide | What is in it |
|---|---|
| [Getting started](getting-started.md) | Run the app, then build a small model from scratch: objects, fields, a relation, search |
| [Admin UI](admin.md) | The no-code builder at `/admin`: objects, fields, labels, search, views, translations, table status |
| [Forms](forms.md) | One form writing a record and its related records (one-to-one and repeatable sections, nested), defined in YAML, laid out with `{token}` layouts |
| [Views](views.md) | Layouts of the record form (HTML with a `{field}` token per field; forms use the same tokens) and columns of the record grid (YAML: order, labels, renderers, virtual columns, sort), from the admin UI or the console |
| [Dashboards](dashboards.md) | Pages of tiles on the records of several objects: numbers, charts, tables of counts and sums, lists of records, with common filters; defined in YAML, seen by the roles chosen, each reader with their own rights; those a member makes for themselves |
| [Languages](i18n.md) | The five languages of the application (English, Italian, French, Spanish, German), adding another; translations of the labels, options and titles, `{t:name}` texts in layouts, the language of each user |
| [Importing records](import.md) | CSV files into an object, all or nothing: the wizard of the records page (columns mapped, a check first) and `record:import` |
| [Users and permissions](access.md) | Signing in, passkeys, users, the permissions of every object and of a restricted field, roles, permissions with conditions (some records, some fields) |
| [Settings](settings.md) | The theme, the language and the formats chosen by the system, a workspace or an account, each level inheriting the one above; a workspace's branding and layout (maximum width, header height); the options of the grids, for the system, a workspace or an object; every stored setting, on the console: `/console/settings`, `/admin/settings`, My account, `preferences:*`, `branding:*`, `setting:*` |
| [Workspaces](workspaces.md) | Several customers on one installation, each with its own model, records, roles and files: hosts, the `workspace:*` commands, resetting one, users in several workspaces, production setup |
| [Deploying with Docker](deployment.md) | From the public image, one file to download; or from the source: The production stack in containers: FrankenPHP (Caddy and PHP, HTTPS, certificates on demand for the workspaces' own domains), the worker, the periodic commands, PostgreSQL and Redis; `compose.prod.yaml`, the env file, `make stack-*`, TLS, updates, backups |
| [Versions and releases](releasing.md) | The application's version (`VERSION`, `CHANGELOG.md`): which number changes when, where it shows (the footer, `system:version`, `app_version` in Twig), releasing one |
| [Renaming and archiving](lifecycle.md) | New machine names for objects and fields (table, columns and every reference follow), archiving with the data kept, restoring, purging for good |
| [Workflows](workflows.md) | When something happens to a record, a series of steps: before the write (change or refuse it) or after it (write other records); or run by someone from a record's page (manual, with a form); YAML from `/admin/workflows`, with permissions, versions and runs |
| [A record's history](history.md) | Who created, changed and deleted a record, which fields from what to what, through which path; the History panel of a record's page and what each reader sees of it |
| [The REST API](api.md) | Systems outside the workspace calling it over HTTP with an API key acting as a role, members with personal tokens acting as themselves, and applications (OAuth 2, such as claude.ai) a member allowed: the keys page `/admin/api-keys`, `/admin/api-apps`, `/account/api-tokens`, `api:key:*`, `oauth:gc`, the model, records read and written, files, the messages, OpenAPI, errors, limits |
| [The MCP server](mcp.md) | Assistants (claude.ai, Claude Desktop, Claude Code) connected to a workspace through the Model Context Protocol, as the member who allowed them or a key: turning `/mcp` on, connecting, the tools (reading, writing records, running manual workflows, building the model as a draft package, changing it in place), the `design_app` prompt, the resources, the protocol revisions served |
| [The assistant in the application](assistant.md) | A chat panel on every page, a model (Claude, or any served through OpenAI's protocol) with the MCP server's tools acting as the member, every change shown and allowed first: the installation's model (`secrets:set ASSISTANT_DSN`), turning it on at `/admin/settings/assistant`, `assistant.use`, the month's tokens per plan, the conversations |
| [The portal](portal.md) | The people a workspace models as records (customers, employees) signing in at `/portal` with their own access, never a member's: portal objects and their email field, the Portal access card and column, invitations, resets, an identity following its record, `portal:*` |
| [Portal recipes](portal-recipes.md) | Building the frontend a portal's people use: a Symfony application, a single-page application, a mobile app, signing in with OpenID Connect and calling the API |
| [Messages](messages.md) | The members writing to each other at `/messages`, between two or in groups: `messages.use`, replies, editing and deleting, what is unread, who reads what, their API |
| [Notifications](notifications.md) | The bell in the top bar and the history at `/notifications`, by email too for those who choose it; who gets them, how long they're kept |
| [Tables loaded into the database](database-tables.md) | Tables loaded into the data schema by hand (a dump, a script): listed greyed in the admin, with what they hold and whether they can become an object |
| [Packages](packages.md) | A model as a package of YAML documents: exporting objects, views, forms and translations, validating a package |
| [Console commands](console.md) | Every command, its arguments and options, what it changes in the database |
| [Field types](field-types.md) | The twelve field types, their settings, columns, validation and grid behaviour |
| [Glossary](glossary.md) | The names of the parts of the application, one word per concept: objects, records, views, forms, packages, workspaces |
| [Architecture](architecture.md) | Modules and layers, the boundaries Deptrac enforces, how a definition becomes a table; the styles, the theme and the page layouts with their design tokens |

## At a glance

```bash
make up && make db && make assets          # database, migrations, styles
symfony console access:sync                # permissions and the super admin role
symfony console user:create you@example.com && symfony console rbac:assign you@example.com ROLE_SUPER_ADMIN
symfony serve -d                           # http://127.0.0.1:8000, sign in

symfony console metadata:object:create book Book Books
symfony console metadata:field:create book title text Title --required --settings='{"maxLength":200}'
symfony console metadata:list book
```

Then open `/o/book`: the grid and the forms of the new object are already there. The same can be
done from `/admin`, without the console.
