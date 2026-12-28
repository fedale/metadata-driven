# Getting started

## Requirements

- PHP 8.4+, with `pdo_pgsql`, `intl` and `redis` (the queue of the workflows, and the sessions'
  registry if you keep it there; on Debian or Ubuntu, `sudo apt install php8.4-redis`)
- Composer, the [Symfony CLI](https://symfony.com/download), Docker with Compose

The bundles the app is built on (`fedale/gridview-bundle`, `fedale/setting-bundle`,
`fedale/rbac-bundle`) and the package format (`fedale/metadata-driven-package-format`) come
from Packagist, in their released versions: `composer install` is enough.

## Run the app

```bash
composer install
make up        # PostgreSQL 17, Redis and Mailpit in Docker
make db        # create the database, run the migrations
make assets    # compile the Sass stylesheets (pages do not render without them)
symfony serve -d
symfony run -d --watch=config,src symfony console messenger:consume async scheduler_workflows   # the workflows' worker
```

`MESSENGER_TRANSPORT_DSN` names the queue, in `.env.local`: `redis://localhost:6379/messages`.
`WORKFLOW_SECRETS_KEY` encrypts the workflows' secrets: `symfony console workflow:secrets:key`
prints one, to put there too.
Without the worker, the workflows that run after a write wait in the queue.

Development has no hub for [real time](deployment.md#real-time) (`MERCURE_URL` is empty): an open conversation asks for what
is new every ten seconds, the icons every minute.

This is the development setup. To run the application in production, see
[Deploying with Docker](deployment.md).

### Email

The application sends its emails through the worker too: without it, they wait in the queue.
In development, Mailpit catches every one of them: read them on `http://localhost:8025`. The
Symfony CLI points `MAILER_DSN` at it by itself (`symfony var:export MAILER_DSN`), and
`symfony console mail:test you@example.com` sends one to check.

| Variable | Meaning |
|---|---|
| `MAILER_DSN` | Where emails go: `null://null` (the default) sends nothing; `smtp://user:password@smtp.example.com:587` an SMTP server; a provider's DSN with its bridge (`composer require symfony/mailgun-mailer`, for instance) |
| `MAILER_FROM` | The address they come from; empty for `noreply@<WORKSPACE_BASE_HOST>`. The name shown is the workspace's (`app.mail.sender_name` in the system console) |

In production, set both in `.env.local` (or the vault), and give the sender's domain an SPF
record and DKIM keys for the server or provider that sends: without them, most mailboxes put the
application's emails in spam. Links in an email name the workspace's host, with the scheme and
port of `DEFAULT_URI` (`https://app.example.com` in production, `http://localhost:8000` with the
development server), whoever sends them: never the request's, whose port is what the browser
put in its `Host` header. Set it in `.env.local` to the address the application is reached at.

### The assistant

The [assistant in the application](assistant.md) needs a model:
`symfony console secrets:set ASSISTANT_DSN` with, for instance,
`anthropic://KEY@default?model=claude-opus-5-5` or `openai://KEY@default?model=<model>` (or
`ASSISTANT_DSN=...` in `.env.local`). Without it the assistant stays off. With several web servers, point `LOCK_DSN` at a store they
share (the default, `flock`, locks files on one server only).

### Sessions

Two settings, in `.env.local`, say where the sessions are kept:

| Variable | Meaning |
|---|---|
| `SESSION_DSN` | Where PHP keeps the sessions themselves: `file://` (the default) in PHP's own directory (`session.save_path`), or `file:///a/directory`; `postgres` in the application's database (`core.session`, on a connection of its own); a Redis DSN (`redis://localhost:6379`, the Compose service), its keys under `md:sess:`; any other DSN Symfony reads (`pgsql://…` for another database, `memcached://…`) |
| `SECURITY_SESSION_REGISTRY` | Where the [list of the sessions](access.md#sessions) of the accounts is kept: `postgres` (the default) or a Redis DSN |

With more than one web server, keep both in the database or in Redis: the files of one server are
not the other's. Changing `SESSION_DSN` signs everyone out once, the sessions being elsewhere. With
`SESSION_DSN=postgres`, run [`session:gc`](console.md#sessiongc) every day: Debian and Ubuntu
turn PHP's own clean-up off and clean only their session directory; Redis forgets an expired
session by itself.

`SECURITY_SINGLE_SESSION=1` gives every account [one session at a time](access.md#one-session-per-account).

[Two-factor authentication](access.md#two-factor-authentication) needs `SECURITY_TOTP_KEY`, which
encrypts the accounts' keys: `symfony console user:2fa:key` prints one, to put in `.env.local` and
keep. Without it, 2FA cannot be turned on.

Create your account, as super admin (see [Users and permissions](access.md)):

```bash
symfony console access:sync
symfony console user:create you@example.com --first-name=Ada --last-name=Lovelace
symfony console rbac:assign you@example.com ROLE_SUPER_ADMIN
```

The app answers on `http://127.0.0.1:8000` and asks you to sign in. Run every command through `symfony console`, not
`bin/console`: the Symfony CLI passes the `DATABASE_URL` of the Docker container to PHP.

That address is the default workspace's. Another workspace answers on its own host,
`http://<slug>.localhost:8000`: browsers resolve every `*.localhost` to 127.0.0.1, so it needs no
DNS. The commands work for the default workspace unless you add `--workspace=<slug>` (see
[Architecture](architecture.md#workspaces)). The installation starts with one workspace, `default`;
add others with [`workspace:create`](console.md#workspacecreate) (see [Workspaces](workspaces.md)):

```bash
symfony console workspace:create acme --name="Acme Corp" --admin-email=you@example.com
# then sign in at http://acme.localhost:8000
```

The home page lists the objects; each object has its grid at `/o/<object>`. An object without any
record shows a message in place of the grid, its count and its pager: without fields yet, with
**Add a field** for whoever holds `admin.metadata`; else that there are none yet, and where to create
or import them for whoever may. A filter that matches nothing keeps the grid, to clear it.

### The home page

**Records**, in the top bar, leads to the home page. Its sidebar has these entries, each with how
many links it holds:

- **Objects** (`/`, the home page): the objects of the workspace's sections, in their order (see
  [Navigation](admin.md#navigation--adminnavigation)); then **Other**, the objects in no section
  and not hidden.
- **Forms** (`/forms`): the forms of the sections, in their order; then **Other**, the forms in
  no section.
- **Views** (`/views`): the [grid views](views.md#grid-views) of the sections, in their order; then
  **Other**, those in no section, except the views of a hidden object.
- **Dashboards** (`/dashboards`), for whoever sees one or may create one: those of the sections,
  under each section's title, then **Other**; see
  [Dashboards](dashboards.md).

The sidebar, counts included, is the same on every page of the workspace; under these entries,
**Manage** opens to the admin's sections, for whoever may use them ([Admin](admin.md)). A page may
add entries of its own above, as **My account** does. On a phone, the menu button of the
top bar opens it.

Each link is a tile: an icon for its kind (object, grid view, form), its label and what it opens;
an object's tile shows on the right how many records it holds (the deleted ones left out).
Each user sees only what they may open: an object whose records they may read, a form whose
objects they may create. A section with nothing of that kind to show them is left out of the
page; an archived object too, until it's restored. Next to the title, **Add object** (on Objects)
and **Add form** (on Forms) open the admin's page to create one, for whoever holds
`admin.metadata`. When the page lists more than 20 (the workspace's
[Layout](settings.md#layout) changes the number), a search box under the title keeps only the
tiles whose label holds every word typed, ignoring case and accents. On its right, the lens gives
way to **×** once something is typed: it empties the box, as **Esc** does.

## Working on the bundles

To change a bundle and see it in the app at once, clone it next to this repository and link it
with the [composer-link](https://github.com/SanderSander/composer-link) plugin, installed once
per machine:

```bash
composer global config --no-plugins allow-plugins.sandersander/composer-link true
composer global require sandersander/composer-link

git clone git@github.com:fedale/gridview-bundle.git ../gridview-bundle
composer link ../gridview-bundle     # vendor/fedale/gridview-bundle becomes a symlink to it
composer linked                      # what is linked
composer unlink ../gridview-bundle   # back to the released version
```

`composer.json` and `composer.lock` do not change: the link lives in `vendor/linked-packages.json`
and survives `composer install` and the update of other packages. **Unlink a package before
updating or requiring it** (`composer unlink-all`, then `composer update fedale/<bundle>`):
updated while linked, its constraint in `composer.json` is rewritten to the linked copy's
version (`== 1.3.9999999.9999999-dev`), which no one else can install.

The app's `main` requires released versions only: once a bundle change is merged there, tag a
release of the bundle, then `composer update fedale/<bundle>` in the app. The format works the
same way: package, repository and directory are all `metadata-driven-package-format`
(`composer link ../metadata-driven-package-format`).

## Build a model in five minutes

The example models a small library: books, their authors, and loans. Every command below takes
effect at once: it saves the definition **and** changes the physical table in the same transaction.

### 1. Objects

```bash
symfony console metadata:object:create author Author Authors
symfony console metadata:object:create book Book Books
```

Each object gets a table in the workspace's schema, `data_<id>` (`c_author`, `c_book`), with the system
columns `id`, `created_at`, `updated_at`, `created_by`, `deleted_at`, `sort`, and the system
fields `active`, `listed` and `visible`: Yes / No fields, true by default, listed after the
object's own.

### 2. Fields

```bash
symfony console metadata:field:create author full_name text "Full name" --required
symfony console metadata:field:create author email email Email --unique
symfony console metadata:field:create author born_on date "Born on"

symfony console metadata:field:create book title text Title --required --settings='{"maxLength":200}'
symfony console metadata:field:create book isbn text ISBN --unique --settings='{"maxLength":17}'
symfony console metadata:field:create book pages number Pages
symfony console metadata:field:create book price number Price --settings='{"decimals":2}'
symfony console metadata:field:create book available boolean Available
symfony console metadata:field:create book genre select Genre \
  --settings='{"options":[{"value":"novel","label":"Novel"},{"value":"essay","label":"Essay"}]}'
```

The [field types guide](field-types.md) lists every type and its settings.

### 3. A relation

```bash
symfony console metadata:field:create book author relation Author \
  --settings='{"target":"author","onDelete":"restrict","inverseName":"books","inverseLabel":"Books"}'
```

A book now points at its author: the form offers an autocomplete over the authors, the grid shows
the author's name and filters by author, and an author's page lists their books. `restrict` refuses
to delete an author who still has books.

Records are named by their first text field (here `full_name`); choose another one with
`metadata:object:label`.

### 4. Search

By default the search box of a grid looks for every word in every text field, in any order.
Narrow it down when needed:

```bash
symfony console metadata:object:search book --fields=title,isbn
```

### 5. Check

```bash
symfony console metadata:list            # every object
symfony console metadata:list book       # the fields of one
symfony console schema:sync --dry-run    # should print "Up to date." for each object
```

Open `/o/author`, create an author, then `/o/book` and create a book pointing at them.

## Quality checks

```bash
make qa        # coding standard, PHPStan (level max), Deptrac, the test suite
make test      # tests only (starts the database and builds the styles if needed)
make test-parallel   # the same, several files at a time: faster, on databases of its own
```

Integration and functional tests run against the real PostgreSQL test database; each test is
rolled back, DDL included.
