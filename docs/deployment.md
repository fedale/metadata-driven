# Deploying with Docker

There are two ways: [from the public image](#from-the-public-image), one file to download and
nothing to build; or from this repository, the rest of this page, which builds the image and
gives every setting by hand.

## From the public image

> The image is not published yet: `make public-image` builds it on this computer
> ([Versions](releasing.md#the-public-image)).

`docker/standalone/compose.yaml` starts everything: the application, its worker, its periodic
commands, PostgreSQL and Redis. It takes Docker with its Compose plugin, 2.24 or later, about 700 MB of memory,
and no other file:

```bash
docker compose up -d --wait
docker compose exec app telaium admin you@example.com     # the first account, with every right
```

Then open `http://localhost`. `telaium` is the [console](console.md) of the application: `telaium
workspace:list`, `telaium mail:test you@example.com`. It reads the secrets first, which
`php bin/console` run by `docker compose exec` would not find.

**The secrets** (`APP_SECRET`, `WORKFLOW_SECRETS_KEY`, `SECURITY_TOTP_KEY`, `OIDC_SIGNING_KEY` and the two passwords of the database) are
made at the first start by the `setup` service, and kept in the `secrets` volume; the database superuser's in
`database_setup`, which the application's containers don't mount. One given in `.env` before that
start is used instead (a `POSTGRES_PASSWORD` there reaches the application's containers too: better left out). A new version that needs another one makes it.

**The settings** are optional, in a file named `.env` next to `compose.yaml`:

| Variable | Default | Meaning |
|---|---|---|
| `TELAIUM_HOST` | `localhost` | The name it answers on. With a name of your own, and ports 80 and 443 reachable from the Internet, it gets a certificate for it and for `console.<name>` by itself: point both at the server first |
| `HTTP_PORT`, `HTTPS_PORT` | `80`, `443` | Other ports, on `localhost` only: a certificate is asked for on 80 and 443 |
| `MAILER_DSN`, `MAILER_FROM` | no email leaves | See [The settings](#the-settings) |
| `TELAIUM_VERSION` | `latest` | The version to run, `1.21.0` |

Any other variable of [The settings](#the-settings) works too, and wins over what `TELAIUM_HOST` gives. More
[workspaces](workspaces.md), each on a subdomain, need their names in `SERVER_NAME`
(`crm.example.com, console.crm.example.com, sales.crm.example.com`), or a wildcard certificate ([TLS](#tls)).

**To update**: `docker compose pull && docker compose up -d --wait`. The migrations run and the permissions of the new
version are added before it serves.

**To back up**, the database, the files and the secrets together. The second file holds the keys that open the
secrets in the first: keep them safe.

```bash
docker compose exec -T database pg_dump -U postgres -Fc app > app.dump
docker compose exec -T app tar czf - -C / secrets app/var/storage > files.tgz
```

**To restore**, on a new server, before anything is started there:

```bash
docker compose run --rm -T --no-deps --entrypoint tar app xzf - -C / < files.tgz
docker compose up -d --wait database
docker compose exec -T database pg_restore -U postgres -d app --exit-on-error < app.dump
docker compose up -d --wait
```

**To go back to a backup on the same server**, replacing its database:

```bash
docker compose stop app worker cron
docker compose exec -T redis redis-cli FLUSHALL
docker compose exec -T database psql -U postgres -c 'DROP DATABASE app WITH (FORCE)' -c 'CREATE DATABASE app OWNER app'
docker compose exec -T database pg_restore -U postgres -d app --exit-on-error < app.dump
docker compose up -d --wait
```

Redis keeps the settings and the roles with no expiry: not emptied, the ones changed after the backup stay in
force. Everyone signs in again, and the work still in the queue is dropped.

**A forgotten password**, with no email set up: `docker compose exec app telaium user:password you@example.com`
([Console](console.md#userpassword)).

`docker compose down` stops it and keeps the data; with `-v` it **deletes the data and the secrets**.

## From this repository

The application runs in production as a stack of containers, all started from this repository:

| Service | What it runs |
|---|---|
| `php` | [FrankenPHP](https://frankenphp.dev): the Caddy web server with PHP inside. It serves HTTPS on the base host, its subdomains and the workspaces' own domains, and runs the migrations before it starts |
| `worker` | `messenger:consume async scheduler_workflows`: the workflows' runs, the background imports, the emails, the schedules |
| `cron` | The periodic commands of `docker/crontab` (the `*:gc` commands, `workspace:domain:check`), run by [supercronic](https://github.com/aptible/supercronic) |
| `database` | PostgreSQL 17 |
| `redis` | The queue, the sessions, the locks and the caches of roles and permissions and of the settings |

`php`, `worker` and `cron` run the same image, built from the `Dockerfile`. There is no nginx in
front of it: Caddy already handles TLS, HTTP/2 and HTTP/3, compression and static files.

Development doesn't change: the Symfony CLI on the host, with the database, Redis and Mailpit in
Docker (see [Getting started](getting-started.md)). The stack is a separate Compose project
(`metadata-driven-stack`), so it never touches development's database volume.

## The files

| File | What it holds |
|---|---|
| `Dockerfile` | The image: FrankenPHP and PHP 8.4 with its extensions, the dependencies, the compiled styles and assets. Runs as `www-data` |
| `compose.prod.yaml` | The stack, on top of `compose.yaml` (`compose.override.yaml`, development's, is not loaded) |
| `docker/frankenphp/Caddyfile` | The web server's configuration |
| `docker/php/conf.d/` | The PHP settings |
| `docker/docker-entrypoint.sh` | Waits for the database; before the web server starts, creates the `core` schema and runs the migrations |
| `docker/crontab` | The periodic commands |
| `docker/standalone/` | The stack of [the public image](#from-the-public-image) and its scripts; the others don't use them |
| `docker/backup.sh` | The backup of `make stack-backup`, run on the host |
| `docker/postgres/10-app-role.sh` | Creates the application's database role, once, when the database volume is new |
| `.dockerignore` | What the image never takes from the working copy: `.env.local`, `.env.*.local`, `var/`, `vendor/`, the tests |

Build from a clean checkout. The image takes the committed `.env` as its defaults
(`composer dump-env prod`): uncommitted changes to it would end up in the image. The
container's environment overrides every value.

## The settings

The stack reads its settings from one env file, `.env.docker.local` by default. It is ignored
by git, like every `.env.*.local` file. The same file fills the `${...}` of `compose.prod.yaml`
and the containers' environment.

```dotenv
# Required
APP_SECRET=<32 random hex characters>
POSTGRES_PASSWORD=<the database superuser's password>
APP_DB_PASSWORD=<the application role's password, URL-safe: it goes into DATABASE_URL>

# The address
SERVER_NAME=example.com, *.example.com
SERVER_TLS=tls /etc/caddy/certs/fullchain.pem /etc/caddy/certs/privkey.pem
DEFAULT_URI=https://example.com
WORKSPACE_BASE_HOST=example.com
WORKSPACE_DEFAULT=default

# What the application needs besides (see getting-started.md and workspaces.md)
MAILER_DSN=smtp://user:password@smtp.example.com:587
MAILER_FROM=
WORKFLOW_SECRETS_KEY=<workflow:secrets:key>
SECURITY_TOTP_KEY=<user:2fa:key>
ASSISTANT_DSN=
```

| Variable | Default | Meaning |
|---|---|---|
| `APP_SECRET` | none, required | Symfony's secret |
| `POSTGRES_PASSWORD` | none, required | The password of the database superuser, `POSTGRES_USER` (`postgres`) |
| `APP_DB_USER`, `APP_DB_PASSWORD`, `APP_DB_NAME` | `app`, required, `app` | The role the application connects as, and its database. `DATABASE_URL` is built from them |
| `SERVER_NAME` | `localhost, *.localhost` | The names the web server answers on with the certificate of `SERVER_TLS` |
| `SERVER_TLS` | empty | A Caddy `tls` directive for those names (see [TLS](#tls)) |
| `DEFAULT_URI` | `https://localhost` | The address in the links of the emails |
| `WORKSPACE_BASE_HOST` | `localhost` | The base host: the workspaces are its subdomains. Changing it later makes the accounts' [passkeys](access.md#passkeys) useless |
| `MESSENGER_TRANSPORT_DSN`, `LOCK_DSN`, `SESSION_DSN`, `SHARED_CACHE_DSN` | the stack's Redis | The queue, the locks, the sessions and the caches of roles and permissions and of the settings, shared by the containers: a role changed in one (by a workflow in the worker, say), a setting changed on the web server, is seen at once by the others |
| `MERCURE_URL`, `MERCURE_JWT_SECRET` | the stack's hub, its key made from `APP_SECRET` | See [Real time](#real-time) |
| `HTTP_PORT`, `HTTPS_PORT` | `80`, `443` | The ports published on the host |
| `CERTS_DIR` | `./docker/certs` | The host directory mounted at `/etc/caddy/certs` |
| `DUCKDNS_API_TOKEN` | empty | The DuckDNS token, for `SERVER_TLS=import tls_duckdns` |
| `ACCESS_LOG`, `ACCESS_LOG_KEEP` | on, 7 days | See [The access log](#the-access-log) |
| `FRANKENPHP_CONFIG`, `FRANKENPHP_LOOP_MAX` | worker mode on | See [Worker mode](#worker-mode) |
| `STACK_NAME` | `metadata-driven-stack` | The Compose project's name |
| `IMAGE_NAME`, `IMAGE_TAG` | `metadata-driven`, `latest` | The image built |

Without `MAILER_DSN` the application uses `null://null`: every email, invitations and password
resets included, is dropped with no error, in the logs or in the queue. `MAILER_FROM` is the
address they come from, one your email service lets you send from; empty, it is
`noreply@<WORKSPACE_BASE_HOST>`. In the DSN, the `@` of a user name is written `%40`. After a change
to the file, `make stack-up` gives the containers the new values.

Any other variable in the file reaches the application as it is: `MAILER_DSN`,
`ASSISTANT_DSN`, `SECURITY_SINGLE_SESSION` and so on. Every variable in the file reaches the
containers of the application, `POSTGRES_PASSWORD` included. To keep that one out, set it in
the shell that runs `make stack-up` instead.

### OpenID Connect

The applications sign their users in with [OpenID Connect](api.md#openid-connect) once the
installation has a signing key: one RSA key for every workspace, in the environment.

| Variable | Default | Meaning |
|---|---|---|
| `OIDC_SIGNING_KEY` | empty: OpenID Connect off | The private key that signs the ID tokens: a PEM, its line breaks as they are or written `\n`, or the path of a PEM file, relative to the project's directory |
| `OIDC_PUBLISHED_KEY` | empty | A second key, only published: the next one, or the previous |

Generate one with [`oidc:key:generate`](console.md#oidckeygenerate), and keep the file out of the
image: mount it, and set `OIDC_SIGNING_KEY` to its path.

The stack of [the public image](#from-the-public-image) makes one by itself. To rotate it there, set both variables in `.env`:
they win over the one made.

To rotate it without breaking anyone's sign-in:

1. Generate the next key, and set it as `OIDC_PUBLISHED_KEY`. The clients read `/oauth/jwks` again
   when they meet a key they don't know, or after their cache expires: give them a day.
2. Swap them: the next key in `OIDC_SIGNING_KEY`, the previous one in `OIDC_PUBLISHED_KEY`, so the
   ID tokens it signed are still checked.
3. A day later, empty `OIDC_PUBLISHED_KEY`.

## The first deployment, step by step

On a new server, from nothing to the first sign-in. The sections below explain each part.
`example.com` stands for your domain.

1. **The server**: 64-bit Linux with Docker Engine and its Compose plugin, `git` and `make`. The
   stack takes about 600 MB of memory at rest; the build needs more, and some gigabytes of disk.
   Of the stack, only ports 80 and 443 are published (443 also on UDP, for HTTP/3): open them in
   the provider's firewall, with SSH.
2. **The DNS**: an `A` record (and `AAAA`, with IPv6) for `example.com` and one for `*.example.com`,
   both to the server. Check with `dig +short example.com` and `dig +short anything.example.com`.
3. **The certificate**: choose how the wildcard is issued (see [TLS](#tls)). It is the one part
   that depends on who runs your DNS: settle it first.
4. **The code**, a clean clone: `git clone <the repository> metadata-driven && cd metadata-driven`.
   A private repository needs a read-only deploy key on the server.
5. **The settings**: write `.env.docker.local` as in [The settings](#the-settings), readable by
   you only (`chmod 600 .env.docker.local`). The secrets, each different:

   ```bash
   openssl rand -hex 16      # APP_SECRET
   openssl rand -hex 24      # POSTGRES_PASSWORD, then again for APP_DB_PASSWORD
   openssl rand -base64 32   # WORKFLOW_SECRETS_KEY, then again for SECURITY_TOTP_KEY
   ```

   Keep a copy of the file away from the server: without the two keys, the workflows' secrets and
   the two-factor authentication of a restored backup are lost.
6. **Start it**: `make stack-up`. It ends once every container is healthy.
7. **The first account**, in the default workspace and on the system console:

   ```bash
   make stack-console CMD="access:sync"
   make stack-console CMD="user:create you@example.com --first-name=Ada --last-name=Lovelace"
   make stack-console CMD="rbac:assign you@example.com ROLE_SUPER_ADMIN"
   make stack-console CMD="system:admin grant you@example.com"
   ```

8. **Check it**:
   - `https://example.com` signs you in, its certificate valid, and so does
     `https://console.example.com`; `https://nothing.example.com` answers 404;
   - `make stack-console CMD="mail:test you@example.com"` reaches your inbox, not the spam (the
     sender's domain needs the SPF and DKIM records of your email service). It goes through the
     worker and comes from `MAILER_FROM`, as the invitations do; Symfony's own `mailer:test` does
     neither. "Queued" is not "sent": without `MAILER_DSN` nothing leaves, and nothing says so;
   - `make stack-logs` shows no error.
9. **Backups**: schedule `make stack-backup` every night (see [The data](#the-data)), copy it to
   another machine, and restore it once somewhere before you need it.
10. **Turn on two-factor authentication** for your account (`/account/security`), then create the
    other workspaces on the console or with `workspace:create`. A package with many
    records takes its time: `fedale/geo-italy`, which `fedale/registration` requires, writes about
    8,000, in a minute or so.

## Starting it

```bash
make stack-up                       # build the image, start the stack, wait for it to be healthy
make stack-console CMD="access:sync"
make stack-console CMD="user:create you@example.com --first-name=Ada --last-name=Lovelace"   # asks the password
make stack-console CMD="rbac:assign you@example.com ROLE_SUPER_ADMIN"
make stack-logs
make stack-down                     # stops it; the volumes are kept
```

`STACK_ENV=/path/to/file make stack-up` reads another env file. The same commands without
make:

```bash
APP_ENV_FILE=.env.docker.local docker compose --env-file .env.docker.local \
    -f compose.yaml -f compose.prod.yaml up -d --build --wait
```

To try the stack on a workstation, leave the address settings at their defaults. Caddy's own
authority then signs `localhost` and `*.localhost`, and the browser warns once about the
certificate. If the host's ports 80 and 443 are taken, set `HTTP_PORT` and `HTTPS_PORT`. The
redirect from `http://` to `https://` then points at port 443, so open the `https://` address
with its port directly.

## TLS

- **The base host and its subdomains** (the workspaces, the console) need a wildcard certificate.
  Let's Encrypt issues wildcards only through a DNS challenge, which needs the module of your DNS
  provider in Caddy. The image builds FrankenPHP again with [xcaddy](https://frankenphp.dev/docs/docker/#how-to-install-more-caddy-modules),
  adding the modules of the build argument `CADDY_MODULES`: DuckDNS's by default. Either:
  - with [DuckDNS](https://www.duckdns.org) (a free dynamic DNS, whose name's subdomains all
    point at its address): set `DUCKDNS_API_TOKEN` to the account's token and
    `SERVER_TLS=import tls_duckdns` (a snippet of `docker/frankenphp/Caddyfile`). Caddy asks
    Let's Encrypt and renews by itself; no port needs to be reachable from the Internet, so the
    stack can sit behind any port the router forwards (see [Behind a home router](#behind-a-home-router));
  - with another DNS provider: build with its module
    (`docker compose ... build --build-arg CADDY_MODULES="--with github.com/caddy-dns/<provider>"`),
    and add a snippet like `tls_duckdns` for it to the Caddyfile;
  - or put the certificate and its key in `docker/certs/` (ignored by git; readable by
    `www-data`, uid 33, inside the container) and set
    `SERVER_TLS=tls /etc/caddy/certs/fullchain.pem /etc/caddy/certs/privkey.pem`. Renew them
    there and restart `php`.
- **A workspace's own domain** (see [Workspaces](workspaces.md#a-domain-of-its-own)) gets its
  certificate on demand from Let's Encrypt, the first time it is asked for. Before issuing one,
  Caddy asks the application whether the domain is a workspace's (`/_domain-allowed`, on a port
  inside the container only). Ports 80 and 443 must be reachable from the Internet.
- The certificates are kept in the `caddy_data` volume.

### Behind a home router

With DuckDNS the server can run on a home connection, its HTTPS on a port of the router's choice
(the router forwarding, say, its port 49153 to the host's port 443):

```dotenv
SERVER_NAME=myname.duckdns.org, *.myname.duckdns.org
SERVER_TLS=import tls_duckdns
DUCKDNS_API_TOKEN=<the token at the top of duckdns.org's page>
DEFAULT_URI=https://myname.duckdns.org:49153
WORKSPACE_BASE_HOST=myname.duckdns.org
```

The port goes in `DEFAULT_URI` only: the links to the workspaces and the console take it from
there. DuckDNS knows nothing of ports. A workspace's own domain can't get its certificate this
way (it needs ports 80 or 443), and DuckDNS holds one TXT record at a time: the base host's
certificate and the wildcard's are issued one after the other, and the first attempt of one may
fail and be retried a minute later.

No proxy sits in front of the web server, so `SYMFONY_TRUSTED_PROXIES` stays empty. If you put
one in front (several applications on one server), set it to the proxy's address, and pass the
`Host` header through.

## Updating

```bash
git pull
make stack-up
```

`git checkout v1.4.2` instead of `git pull` updates to a release ([Versions](releasing.md)); the footer
of the admin says which version runs.

The image is built again, then `php`, `worker` and `cron` are recreated on it. `php` runs the
migrations before it serves. The worker finishes its message on `SIGTERM`, within 60 seconds.
While `php` restarts, requests are refused for a few seconds.

## Worker mode

The web server runs FrankenPHP's worker mode: each of its PHP threads boots the application
once and keeps it in memory, serving request after request, instead of booting it for every
request as PHP-FPM does. On the sign-in page it serves about twice as many requests a second.

Between two requests, Symfony resets every service that keeps something for one request (the
current workspace and its database session, the user's permissions, the metadata, the settings),
so that nothing one request worked out for its user or its workspace reaches the next.
`tests/Functional/Shared/WorkerModeTest.php` runs requests the way a worker does.

| Variable | Default | Meaning |
|---|---|---|
| `FRANKENPHP_CONFIG` | `worker /app/public/index.php` | The worker's directive. Empty, each request boots the application |
| `FRANKENPHP_LOOP_MAX` | `500` | The requests a thread serves before it starts again, freeing what PHP kept |

Each thread holds its own copy of the application: a setting or a role changed by one request is
seen by the other threads on their next request, through the database and the shared cache.

## Real time

Messages and notifications show on the open pages as they arrive. The web server tells the pages through a
[Mercure](https://mercure.rocks) hub of its own, built into the image: there is no container to add and nothing to set.
What passes through it is never a text, only that something changed (see [Architecture](architecture.md#real-time)).

| Variable | Default | Meaning |
|---|---|---|
| `MERCURE_URL` | `http://php:8082/.well-known/mercure` | Where the application's containers publish. Empty, real time is off: an open conversation asks every ten seconds, the icons every minute |
| `MERCURE_JWT_SECRET` | made from `APP_SECRET` | The key that signs the tokens of the hub, 32 characters at least |

- The browsers listen on `/.well-known/mercure`, on the host of their workspace, its own domain included. Publishing is
  refused there: it takes port 8082, which the stack does not publish on the host.
- Each open tab holds one connection. A proxy in front of the web server must neither buffer that address nor
  close it after a short silence.
- While the hub can't be reached, messages are sent and read all the same, and show within the minute. The
  application's log has the error.

## The data

| Volume | What it holds |
|---|---|
| `database_data` | The database |
| `storage` | `var/storage`: the records' files, the accounts' photos, the branding |
| `imports` | `var/imports`: the CSV files waiting between the import wizard's steps, and for the worker |
| `logs` | `var/log`: the system admins' log, `system_admin-YYYY-MM-DD.log`, and the web server's, [`access.log`](#the-access-log). The rest of the log goes to the containers' output (`make stack-logs`) |
| `redis_data` | The queue, the sessions, the caches of roles and permissions and of the settings |
| `caddy_data`, `caddy_config` | The certificates, Caddy's state |

`make stack-backup` (`docker/backup.sh`) backs up the database and `storage` together, while the
stack runs. Each backup is a directory, `backups/<stack>-<UTC date>-<time>/`, readable by its owner
only, holding `app.dump` (every workspace) and `storage.tgz`:

```bash
make stack-backup                                             # backups/, the newest 7 kept
make stack-backup BACKUP_DIR=/srv/backups BACKUP_KEEP=30
```

A backup takes its name once it is whole and both files read back; only then are the oldest of the
same stack beyond `BACKUP_KEEP` deleted, so one that fails deletes nothing. It ends with an error
when the stack does not run, or another backup does.

Every night at 3:15, in the crontab (`crontab -e`) of a user that may run Docker:

```
15 3 * * * cd /home/you/metadata-driven && make -s stack-backup >> "$HOME/stack-backup.log" 2>&1
```

Two things it leaves to you:

- **a copy on another machine**: a backup on the server's own disk is lost with it. It holds the
  accounts and the records unencrypted: encrypt what you send elsewhere;
- **the settings**, `.env.docker.local`: not in the backup, since its two keys would open the secrets
  in it. Keep them apart, but keep them.

The queue, the sessions and the CSV imports in progress are not backed up.

To restore a backup, in the stack it comes from or in a new one started once with the same
`WORKFLOW_SECRETS_KEY` and `SECURITY_TOTP_KEY`. **This replaces its database**. From the backup's
directory, the last command from the project's:

```bash
docker compose -p metadata-driven-stack stop php worker cron
docker compose -p metadata-driven-stack exec -T redis redis-cli FLUSHALL
docker compose -p metadata-driven-stack exec -T database psql -U postgres \
    -c 'DROP DATABASE app WITH (FORCE)' -c 'CREATE DATABASE app OWNER app'
docker compose -p metadata-driven-stack exec -T database \
    pg_restore -U postgres -d app --exit-on-error < app.dump
docker run --rm -v metadata-driven-stack_storage:/storage -v "$PWD":/backup:ro alpine \
    tar xzf /backup/storage.tgz -C /storage
make stack-up
```

Redis keeps the settings and the roles with no expiry: not emptied, the ones changed after the backup
stay in force. Everyone signs in again, and the work still in the queue is dropped.

The files stored after the backup stay in the volume. `make stack-up` runs the migrations newer
than the backup.

## The access log

The web server writes a line of JSON per request in `var/log/access.log`, in the `logs` volume, so that it outlives the
containers, which an update replaces. It answers "who asked for what, and when": the time, the IP address, the host, the
method, the address, the status, the duration and the browser.

- The address is kept **as it was asked**: `/%61pi/v1/objects` stays so, where the application reads `/api/v1/objects`.
- **Left out**: what follows the `?` (searches, codes), the headers (cookies, tokens), and the secrets in the path of some
  links (a password reset, an invitation, a webhook). A `*` takes their place.
- A new file starts every night at midnight, or at 50 MB, and the old ones are compressed. They are deleted after
  `ACCESS_LOG_KEEP`.

| Variable | Default | Meaning |
|---|---|---|
| `ACCESS_LOG` | `import access_log` | Empty (`ACCESS_LOG=`), no access log |
| `ACCESS_LOG_KEEP` | `7d` | How long the closed files are kept: `3d`, `720h` |

An IP address is **personal data**: say in your privacy notice that you keep it, why and for how long, and keep it no longer
than you need. `make stack-backup` does not copy these files.

The addresses with an encoded letter in their path, in all the files:

```bash
docker compose -p metadata-driven-stack exec php \
    sh -c 'zcat -f var/log/access*.log* | grep -E "\"uri\":\"[^\"]*%[0-9A-Fa-f]{2}"'
```

Many are innocent: a space or an accent is encoded too. A letter or a digit (`%61`, `%2F` in the first part) has no reason to be.

## The database role

The application connects as `app`, an ordinary role that owns its database: not a superuser,
not `BYPASSRLS`, so row-level security applies (see
[Workspaces](workspaces.md#running-in-production)). `docker/postgres/10-app-role.sh` creates it
when the database volume is created. It doesn't run again on an existing volume: to change the
role's password there, use `ALTER ROLE` as `postgres`.

## Not yet

- **One server only**: the volumes are local. Several servers need shared storage for the files
  and a database outside the stack.
