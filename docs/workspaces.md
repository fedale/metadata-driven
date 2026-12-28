# Workspaces

One installation serves several **workspaces**: customers, companies or teams, each building an
application of its own. A workspace has its own objects, fields, views, forms, records, roles,
files and installed packages, and sees nothing of the others. Users are shared: one account
can be a member of several workspaces, with different roles in each.

An installation starts with one workspace, `default`, which holds everything that existed before
workspaces did. You add the others from the console.

## Where a workspace lives

Each workspace answers on a host of its own, `<slug>.<base host>`:

| Address | Workspace |
|---|---|
| `https://acme.example.com` | `acme` |
| `https://globex.example.com` | `globex` |
| `https://example.com`, or any other host | the default workspace (`WORKSPACE_DEFAULT`) |

An unknown or suspended workspace answers 404. In development the base host is `localhost`, and
browsers resolve every `*.localhost` to 127.0.0.1, so `http://acme.localhost:8000` works without
any DNS.

A workspace can also answer on a domain of its own, `crm.acme.com`: see
[A domain of its own](#a-domain-of-its-own).

| Setting | Default | What it does |
|---|---|---|
| `WORKSPACE_BASE_HOST` | `localhost` | The host the workspaces' hosts end with |
| `WORKSPACE_DEFAULT` | `default` | The workspace of the base host, of any other host, and of a command without `--workspace`. Empty: every request names its workspace, and a command without `--workspace` works for none |

## The system console

System admins manage the workspaces from the **system console**, at
`https://console.<base host>` (`console.localhost` in development), with their ordinary account.
In a workspace, their account menu (the avatar in the top bar) links to it: **System console**.
The console is a host of its own, so they sign in there again, a session of its own:

```bash
symfony console system:admin grant olga@example.com    # olga may enter the console
symfony console system:admin                          # the system admins
symfony console system:admin revoke olga@example.com  # their console session ends
```

- **Workspaces**: the list (members, objects, status, plan), a new one (its slug, its name, and its first
  admin, invited: the link goes to them by email, from the workspace, and is shown once too; they
  accept it on the workspace's host, with their account or a new one, and hold its super admin
  role), rename (its name; the slug stays, it is the workspace's address), suspend or resume,
  reset (see [Resetting a workspace](#resetting-a-workspace)), delete (typing the slug back; never
  the default workspace).
- **Accounts**: every account of the installation (its workspaces, whether it is active or still
  has to choose its password, its last sign-in), searched by email or name. **Create account**
  makes one ready to use, a member of the workspaces you tick with its roles in each (none is
  allowed): a welcome link by email lets the person choose the password, or you give one,
  typed or generated, that they change at their first sign-in (see
  [Accounts made for someone else](access.md#accounts-made-for-someone-else)). An address that
  has an account already is said so: add it to the workspaces ticked instead. **Send the link
  again** for an account that hasn't chosen its password. A workspace's page has **Create
  account** too, with the workspace ticked.
- **A workspace's page** is laid out like the account's pages: a menu of its sections on the
  side (General, Plan, Domain of its own, Members, Danger zone), each section a card of settings
  with a title and a line of help on the left and the controls on the right. General has its
  address, its name and its status; the danger zone, last, has reset and delete.
- **A workspace's members**: give or take the super admin role, remove, invite another admin.
- **Its pending invitations**, whoever sent them: revoke one, and its link stops working. Revoking
  one takes back the super admin role an invitation gave to the email ahead of the acceptance,
  unless the email is already a member.
- **A member's account**: deactivate it, or activate it again. Accounts belong to the whole
  installation, so this applies in every workspace and on the console (see
  [Deactivating an account](access.md#deactivating-an-account)). You can't deactivate your own.
- **A workspace's plan**, and its workflow steps this month (see [Plans](#plans)).
- **A workspace's own domain**: set, verify, remove (see [A domain of its own](#a-domain-of-its-own)).
- **Package indexes** offered to every workspace.
- **Workflows** on the platform's events: a workspace created, a member added; install a package,
  give a role (see [Workflows](workflows.md#the-system-admins-workflows)).
- **Settings**: the theme, the language and the formats of every workspace that chooses none,
  and of the console (see [Settings](settings.md)); and **Every stored setting**, any value of
  `fedale/setting-bundle`, of the system and of every workspace (see
  [Every stored setting](settings.md#every-stored-setting)).

Every change made on the console is recorded in the **system admins' log**: who made it, from
which address, on which workspace, and how it ended. Read it under **Log**, the newest first:
filter it by date, by who, by action, by workspace or by outcome, or search it; a workspace's page
links to its own lines (**Its log**). Each line is kept a year (`system-log:gc`), and written as
JSON to `var/log/system_admin.log` too, for your log tool (see
[Running in production](#running-in-production)). It covers every change made on the console
(workspaces, members, invitations, accounts created or added, welcome links sent again, package indexes, workflows, settings with their old
and new values), what was refused and why, the sign-ins to the console, accepted and refused, and
the commands that change the system (see
[Console commands](console.md#the-commands-that-change-the-system-are-logged)). A setting whose
name or namespace says it holds a secret (a password, a token, an API key, a DSN, any `…_key`) is
logged as `***`, and so are the user name and password of any URL in a logged value
(`smtp://***@mail.example.com`). The names are a guess: give a secret setting a name that says so.

The console is no workspace: a system admin has no power inside a workspace unless they're a member there,
with a role. Only system admins sign in there, and only the command line makes system admins. The slug
`console`, and `admin`, `www`, `api`, `mail`, `static`, are reserved: no workspace takes them.

## Creating and managing workspaces

```bash
# A workspace ready to use: its schema, its permissions, its first admin, a package
symfony console workspace:create acme --name="Acme Corp" --admin-email=anna@example.com --package=fedale/registration

symfony console workspace:list                     # slug, name, status, plan, members, objects
symfony console workspace:rename acme "Acme Inc."   # its name; the slug, so its address, stays
symfony console workspace:plan acme business       # its plan (without one: shown)
symfony console workspace:suspend acme             # 404 for its requests, its data kept
symfony console workspace:resume acme
symfony console workspace:reset acme               # empties it and keeps it; asks for the slug again
symfony console workspace:delete acme              # asks for the slug again; can't be undone
```

The slug is lower case letters, digits and dashes. It becomes the first label of the workspace's
host, so choose it as you would a subdomain. The default workspace can't be deleted. See
[Console commands](console.md#workspaces) for every option.

### Resetting a workspace

A reset empties a workspace and keeps it, to start it again from nothing: on its page of the
console (**Reset the workspace**, at the bottom) or with `workspace:reset`. It can't be undone:
back the database up first.

| Goes, for good | Stays |
|---|---|
| Its records, objects, fields, object groups, forms, views, navigation and translations; the tables loaded into its schema | The workspace: its slug, name, plan and status |
| Its roles, permissions, assignments and record policies (its permissions are then made again, as for a new workspace) | Its members and their sessions: the super admins with their role, the others with none |
| Its installed packages, its workflows with their versions, runs, secrets and webhooks | Its domain, settings, branding and package indexes |
| Its API keys, the records' activity, imports and notifications, the [messages](messages.md) between its members | Its members' personal tokens and the applications they allowed (OAuth), their drafts of packages ([MCP](mcp.md#building-the-model)) and conversations with the [assistant](assistant.md), its workflow steps and assistant tokens counted this month |
| Its files, with their bytes | The system admins' log, where the reset is written with what it emptied |

Its pending invitations stay for the super admins only (an invited admin can still accept); the
others are revoked, since the roles they would give are gone. The command first shows what the workspace
holds (objects, records, forms, views, roles, workflows, packages, files, API keys), the page on
request (**Count what it holds**: it counts every record table); both then ask for its slug
again. The default workspace may be reset.

**Set it up as a new workspace** (`--reprovision`) runs the system admin's workflows on
*a workspace created* again once it is empty, e.g. to install its starter package again (see
[Workflows](workflows.md#the-system-admins-workflows)).

## A domain of its own

A workspace can answer on a domain of its own, `crm.acme.com`, as well as on its subdomain. Its
owner proves the domain is theirs with a DNS TXT record; once it's found, the domain answers and
the subdomain redirects there.

[Passkeys](access.md#passkeys) don't work on such a domain: its members sign in with their password there.

A system admin sets it on the workspace's console page, under **Domain of its own**: the domain,
the TXT record to publish, **Verify now**, **Remove the domain**, and its state (waiting for its
record, verified, record missing since a date, no longer answering). The same with commands:

```bash
symfony console workspace:domain:set acme crm.acme.com   # prints the TXT record to publish
symfony console workspace:domain:verify acme             # looks the record up now
symfony console workspace:domain:remove acme             # its subdomain answers again
symfony console workspace:domain:check                   # every domain, daily (cron)
```

1. `workspace:domain:set` prints the record: a `TXT` record named `_md-verify.crm.acme.com`, holding
   `md-verify=…`. Whoever controls the domain's DNS publishes it, and points the domain at the
   server (a `CNAME` to the base host, or the server's address).
2. `workspace:domain:verify` looks it up. Found, the domain answers. DNS changes can take a while
   to spread: try again later if it isn't found yet.
3. From then on, the workspace's subdomain (`acme.example.com`) redirects `GET` and `HEAD` requests
   to the domain, so a user has one session and one set of cookies. The redirect is temporary
   (`302`): removing the domain takes effect at once, with no browser holding on to it. Other methods
   are still served on the subdomain, so a webhook or a form posted to the old address keeps
   working.

Run `workspace:domain:check` every day. It looks every record up again. A pending domain whose
record has been published since starts answering. A verified domain whose record is gone keeps
answering for 7 days, so a DNS change gone wrong can be fixed before its links break; past that,
it stops answering. From the moment its record is found missing, though, the subdomain stops
redirecting there and serves the workspace itself: the domain may have changed hands, and a
redirect would hand the new owner the links' tokens (a password reset, an invitation). When a
verified domain's record goes missing, the workspace's super admins get a notification (their
bell, and an email if they chose it) with the record to publish again; once, not at every check.
The command exits with `1` when a domain has lapsed, so cron mails you.

```cron
30 4 * * *  cd /srv/metadata-driven && php bin/console workspace:domain:check --quiet
```

A domain is refused when it's the base host or under it, `localhost`, an IP address, or another
workspace's. An international domain is stored in its ASCII form (`xn--…`), which needs PHP's
`intl` extension. A domain never reaches the system console. Setting, verifying and removing a
domain, on the console or with the commands, are recorded in the system admins' log.

### Its certificate

The wildcard certificate of the base host doesn't cover a workspace's domain. Let the web server
issue one on demand, the first time the domain is asked for, and ask the application first
whether the domain is a workspace's: `GET /_domain-allowed?domain=crm.acme.com` answers `200` for
a domain an active workspace answers on, `404` for any other, on any host. Without that question
anyone could point a name at your server and have it request certificates for it.

With Caddy:

```caddyfile
{
    on_demand_tls {
        ask http://localhost:8000/_domain-allowed
    }
}

*.example.com, example.com {
    tls /etc/ssl/example.com/fullchain.pem /etc/ssl/example.com/privkey.pem
    reverse_proxy localhost:8000
}

https:// {
    tls {
        on_demand
    }
    reverse_proxy localhost:8000
}
```

Caddy adds the domain to the question (`?domain=crm.acme.com`). Traefik and others need a plugin
for the same; without one, add each domain's certificate by hand once it's verified.

The workspace's links use its domain once it's verified: the invitations, the password resets,
the notifications' emails and the workspace switcher of the top bar. They're built as
`https://<domain>/…`, with no port, whatever `DEFAULT_URI`'s scheme and port; the web server serves
the domain over TLS. While the domain's record is missing, the links go back to the subdomain.
Links sent earlier on the subdomain keep working, through the redirect. A webhook's address is
shown on the host you're on: it keeps working on the subdomain too, since a `POST` isn't
redirected.

Mail still goes out as `noreply@<base host>`.

## Plans

A workspace is on a **plan**, which limits what it uses. The plans are in
`config/packages/plans.yaml`, with the code:

```yaml
parameters:
    app.default_plan: unlimited          # a workspace with no plan of its own
    app.plans:
        starter:
            label: Starter
            workflow_steps_per_month: 5000   # ~ for no limit
            emails_per_month: 1000
            assistant_tokens_per_month: 2000000
            portal_users: ~
        business: { label: Business, workflow_steps_per_month: 100000, emails_per_month: 20000, assistant_tokens_per_month: 20000000, portal_users: ~ }
        unlimited: { label: Unlimited, workflow_steps_per_month: ~, emails_per_month: ~, assistant_tokens_per_month: ~, portal_users: ~ }
```

- **Workflow steps a month**: the steps its workflows run in a calendar month (the database's
  date). Once spent, no run starts until the next month: a manual run, a queued one, a scheduled
  one, a webhook's, a waiting one resuming fail, telling why; a write a workflow guards before it
  is refused. A run that started finishes, whatever it spends. Its admins see the month's steps
  on the workflows page, warned from 80%. See [Workflows](workflows.md#runs-and-limits).
- **Emails a month**: the emails its workflows send in a calendar month, one per recipient
  (`send_email`, and the emails of `notify`). Once spent, a `send_email` fails and a `notify`
  reaches the bells only. The console shows the month's emails next to the steps.
- **Assistant tokens a month**: the tokens the [assistant in the application](assistant.md) may
  use in a calendar month, for all the members, every token of its requests counted. Once spent,
  it answers no more until the next month. Its admins see the month's tokens on
  `/admin/settings/assistant`.
- **Portal users**: the [portal](portal.md) users it may have, every portal object's together:
  its portal identities, invited, active or deactivated (a deactivated one keeps its place;
  removing an access frees it). The members are never counted. Once reached, no access is given
  (the admin is told why) and no sign-up goes on: the sign-up page says it's closed, and a link
  already mailed no longer confirms. The Portal page of a portal object shows how many there are
  against the limit. No limit in the plans shipped: give one to the plans that need it.
- **Choosing one**: in the console, on the workspace's page; `workspace:create --plan=…`;
  `workspace:plan <slug> <plan>`. A workspace whose plan is no longer configured is on the
  default one.

## Working on one workspace from the console

The application's commands work for the default workspace unless you name another one with
`--workspace`:

```bash
symfony console metadata:list --workspace=acme
symfony console metadata:object:create invoice Invoice Invoices --workspace=acme
symfony console rbac:assign --workspace=acme anna@example.com ROLE_SUPER_ADMIN
```

To run one command for every workspace, each in a process of its own:

```bash
symfony console workspace:run --all -- metadata:files:gc
symfony console workspace:run --only=acme --only=globex -- access:sync
```

`workspace:run` carries on past a workspace that fails, prints each workspace's output under its slug, and
fails at the end when one of them did.

## Users

A user is one email and one password for the whole installation. A **membership** lets them sign
in to a workspace:

A workspace's admins manage its members on the **Members** page of the admin (`/admin/members`):
invite someone by email (they accept with a link, signing in or creating their account), tick
their roles, remove them. From the console, where the system admin adds an account at once:

```bash
symfony console user:create anna@example.com --workspace=acme      # a new user, a member of acme
symfony console workspace:member:add globex anna@example.com        # an existing user, now of globex too
symfony console workspace:member:list globex
symfony console workspace:member:remove globex anna@example.com     # her sessions there end
```

- Signing in to a workspace you're no member of fails like a wrong password.
- You sign in to each workspace on its own: a session, and a "keep me signed in" cookie, belong to
  the workspace they were opened in, even when you're a member of several.
- Roles and permissions belong to the workspace. An admin of `acme` has no rights in `globex`
  until someone gives them a role there.
- A member of several workspaces gets links to the others in the top bar.

The system admin has no special power inside a workspace: they work in it as a
member with a role, like anyone else. A workspace's own admins change its model, with the
permissions of [Users and permissions](access.md).

## Packages

Every workspace installs and upgrades its packages on its own, and may stay on another version than
its neighbours. To upgrade every workspace:

```bash
symfony console workspace:run --all -- metadata:package:upgrade fedale/registration
```

A workspace that changed the package (a field added, a label changed) keeps its changes; one where
the upgrade stops (a conflict, a field of its own named like a new one) is listed at the end, to
resolve with `--workspace=<slug>`. See [Packages](packages.md#packages-and-workspaces).

The package catalog is offered to every workspace. You can offer more indexes the same way, which
the workspaces can use but not remove:

```bash
symfony console system:package:repo add acme-extra https://packages.acme.example/index.json --key=<public key>
```

## Files

Each workspace's files are in a directory of its own in the file storage (`RECORD_FILES_DIR`), named
after the workspace's id. The same file uploaded twice to one workspace is stored once; two workspaces
never share a stored file. `workspace:delete` deletes the workspace's directory, and
`metadata:files:gc` runs per workspace (`workspace:run --all -- metadata:files:gc` on a schedule).

## Running in production

The Docker stack of [Deploying with Docker](deployment.md) does most of what follows: the
application role, the worker, the periodic commands, the certificates of the workspaces' own
domains. The notes below apply to any installation.

- **DNS and TLS.** Point a wildcard record, `*.example.com`, at the server, and serve a wildcard
  certificate: it covers the console's host, `console.example.com`, too. Pass the `Host` header through any proxy. If you set Symfony's
  `framework.trusted_hosts`, allow the subdomains: `'^(.+\.)?example\.com$'`, and the
  workspaces' own domains. A workspace's own domain needs a certificate of its own, which the wildcard
  doesn't cover: see [Its certificate](#its-certificate).
- **The database role.** Connect the application as an ordinary role that owns the tables, not
  as a superuser. Row-level security, the database's own check that no workspace reads another's
  rows, doesn't apply to superusers or to roles with `BYPASSRLS`. The Docker database of
  development connects as a superuser: there the application's own filters do the work alone.

  ```sql
  CREATE ROLE metadata_app LOGIN PASSWORD '…' NOSUPERUSER NOBYPASSRLS;
  -- Create the database owned by it, or hand it the schemas and tables of an existing one.
  ```

- **Settings.** Set `WORKSPACE_BASE_HOST` to your domain, and `WORKSPACE_DEFAULT` to the workspace of the
  bare domain, or empty if the bare domain should answer 404.
- **Migrations and caches** work across workspaces: run `doctrine:migrations:migrate` once, as
  before; it is not a per-workspace command.
- **The workflows' worker.** Run `php bin/console messenger:consume async scheduler_workflows --time-limit=3600`
  under a supervisor (systemd, Supervisor), against the Redis of `MESSENGER_TRANSPORT_DSN`, with
  the PHP `redis` extension; on each deploy, `messenger:stop-workers` (the supervisor starts it
  again, on the new code). It serves every workspace: each message names its own. One worker only
  consumes `scheduler_workflows` (the schedules): two would start each scheduled workflow twice;
  more workers may consume `async` alone. What broke
  outside a run's steps is kept: `messenger:failed:show`, `messenger:failed:retry`.
- **The workflows' secrets** are encrypted with `WORKFLOW_SECRETS_KEY` (`workflow:secrets:key`),
  one key for the installation, kept as a real secret (the vault, the environment), never in
  `.env`: losing it loses every workspace's secrets; changing it, too.
- **Logs.** The application logs to `stderr` in production, for a container's log collector;
  set `LOG_TARGET` to a file path to write there instead. The system admins' log goes to
  `var/log/system_admin.log` (`system_admin.log-YYYY-MM-DD`, one file a day, the last 366 kept),
  one JSON object per line: ship it to your log tool, since a container's `var/` is gone with the
  container. The same lines are in the database, `core.system_admin_log`, for the console's
  **Log** page; schedule `system-log:gc` to delete them past a year (see
  [Console commands](console.md#system-loggc)).
- **The storages of files** (`RECORD_FILES_DIR`, `ACCOUNT_PHOTOS_DIR`, `BRANDING_DIR`) live outside
  the releases and are backed up with the database (see [Architecture](architecture.md)).
- **Several web servers** must share the caches of roles and permissions and of the settings
  (the `rbac.cache` and `settings.cache` pools, `config/packages/cache.yaml`): a role or a setting
  changed on one server deletes its key there only, and a pool of each server's own would keep
  the old roles or settings on the others (an MCP server turned off, still on elsewhere). Set
  `SHARED_CACHE_DSN` to a Redis server they share (`redis://redis.internal:6379`); empty, the
  default, they are kept in files on each server. The same holds for a worker on another machine,
  since a workflow can change roles too.

## Upgrading an installation from before workspaces

1. Back up the database and the file storage.
2. Run the migrations: the installation becomes the `default` workspace, its users members of it,
   its records where they were. Everyone signed in is signed out once: their sessions predate
   workspaces.
3. Run `symfony console workspace:files:move` once: it moves the stored files into the default
   workspace's directory. Until then they stay readable where they are.
4. Set `WORKSPACE_BASE_HOST`, then create the other workspaces.

## Not yet

- Signing up to a workspace on one's own: a member is invited, or an account is made for them
  ([Access](access.md#the-members-page--adminmembers)). A [portal's](portal.md#signing-up--portalobjectregister) users can.
- One sign-in for all the workspaces a user belongs to: you sign in to each host.
- Moving a workspace to a database of its own.
- Billing: a plan limits, nothing charges for it; limits on the members, the records or the files.

How it works inside (the schemas, the session's workspace, row-level security) is in
[Architecture](architecture.md#workspaces).
