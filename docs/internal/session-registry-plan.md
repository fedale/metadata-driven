# Plan: a registry of the sessions, and signing out the ones you choose

Status: **done** on 2026-11-28 (approved the same day, with the three recommended options of
"Still to decide"). Phase 0 (persistent remember-me tokens) done on branch `remember_me_tokens` on
2026-11-28: the configuration (`token_provider.doctrine`), `core.rememberme_token` (migration
`Version20261128120000`), the tests. Symfony 8.1's persistent handler binds the signature
properties to the token too, so the workspace, the password and the single session still end a
cookie; a cookie that fails is deleted, so one replayed on another workspace's host now stops
working on its own too (`WorkspaceMembershipTest`); merged into `main` on 2026-11-28.

Phase 1 (the registry in PostgreSQL) done on branch `session_registry` on 2026-11-28:
`SessionRegistry` and `SessionRecord` (User Application, `Session/`, where the single session's
classes moved too), `DbalSessionRegistry` on `core.user_session` (migration `Version20261128140000`,
which drops the stamp of `core.app_user`), `UserSessions` (revoking deletes the cookies' tokens),
the session id in `SecurityUser` checked by `UserProvider::refreshUser()`, `user:sessions:gc`. Found
on the way: Symfony calls a remember-me sign-in interactive too (`RememberMeAuthenticator`), told
apart by its class; a sign-in in a browser already signed in (the account page saving the name)
keeps its session; the password changed or reset revokes every session, a membership removed the
ones of its workspace; the sessions of before the registry get a record at their next request.
`user:sessions:gc` is run from cron like the other `*:gc` commands, not by the scheduler (the
application has no default schedule's worker).

Phase 2 (the registry in Redis) done on branch `session_registry_redis` on 2026-11-28:
`RedisSessionRegistry` (a hash per session expiring `app.session.keep_days` after it ended, a
sorted set per account, an index of the series, a sorted set of the ends for `purge()`; revoking and
touching atomic per session, `HSETNX` and two Lua scripts), `SessionRegistryFactory` choosing the
storage from `SECURITY_SESSION_REGISTRY` (the interface's service in services.yaml: a factory,
since the choice is made at runtime). `SessionRegistryTestCase` runs against both, and
`RedisUserSessionsTest` runs `UserSessionsTest` with the registry in Redis (keys under `md_test:` in
the tests).
Merged into `main` on 2026-11-28.

Phase 3 (the page) done on branch `account_sessions` on 2026-11-28: "Your sessions" on
`/account` (`AccountController`: the list, `POST /account/sessions/{id}/revoke`, `POST
/account/sessions/revoke-others`, the `submit` CSRF token like the other buttons of the account);
`DeviceLabel` (regular expressions, decided after the review); `SignedInSession`, the interface the
security user implements so that the UI layer reads the session's id; English and Italian texts.
The plan is complete with it.

Every account gets a list of its sessions on its account page (`/account`): the device and
browser, a truncated IP, the workspace or the console, the last activity. Any of them but the
current one can be signed out from there, or all of them at once; the current one signs out with
**Sign out**, as today. One session per account (`SECURITY_SINGLE_SESSION`, branch
`single_session`) stays, rebuilt on the registry.

## Decisions taken (the user, 2026-11-28)

1. **A registry of the sessions** for every account, whatever `SECURITY_SINGLE_SESSION` says.
2. **Its storage chosen by configuration: PostgreSQL or Redis**, both in this work.
3. **Persistent "keep me signed in" tokens** (Symfony's `token_provider`) instead of signed cookies.
4. **The IP truncated** before it is stored.
5. **Where PHP keeps the sessions themselves** (`SESSION_DSN`, `framework.session.handler_id`) is
   a separate piece of work, not this one.
6. `SECURITY_SINGLE_SESSION` stays; the session list and signing out a chosen session work with
   it on or off.

## How it works

### The registry

`SessionRegistry` (User module, Application), one record per session:

| Field | |
|---|---|
| `id` | 128 random bits, hex; the session's token carries it |
| `user_id` | the account (users are global) |
| `workspace_id` | the workspace signed in to; null: the system console |
| `created_at`, `last_seen_at` | when it started, its last request (written once a minute at most) |
| `active_until` | until when it may still be in use: its PHP session's idle lifetime after `last_seen_at`, or its "keep me signed in" token's |
| `remember_me_series` | the series of its persistent token, if any |
| `ip` | truncated (`IpUtils::anonymize()`: IPv4 to /24, IPv6 to /48) |
| `user_agent` | the browser's, cut to 255 characters; shown as "Firefox on Linux" (see decision 2 below) |

Operations: `start()`, `touch()`, `find()`, `activeFor(user)`, `revoke(id)`,
`revokeAllExcept(user, id)`, `purge(before)`.

- **Checked on every request.** `SecurityUser` carries the session id instead of today's stamp;
  `UserProvider::refreshUser()` keeps it only while its record is in the registry and not revoked,
  so `isEqualTo()` signs a revoked session out at its next request: one lookup by primary key (or
  one Redis `GET`).
- **Signing in** (`LoginSuccessEvent`, interactive) starts a record. A sign-in from a "keep me
  signed in" token goes on with the record of its series: the same device.
- **Signing out** revokes the current record. Changing the password revokes every other one (today
  the password hash already signs them out; the list then shows the truth).
- **One session per account** becomes: a typed password while `activeFor(user)` is not empty asks
  in the dialog (as now); signing in revokes every other record. The stamp and
  `core.app_user.session_stamp` / `session_active_until` go away (a migration).

### The storage

`SECURITY_SESSION_REGISTRY` chooses it:

- **`postgres`** (default): the table `core.user_session` (Dbal, like the other `core` tables of
  the User module), indexed on `(user_id, active_until)`.
- **`redis://…`** (a DSN, the connection made by `symfony/cache`'s `RedisAdapter::createConnection()`;
  the `redis` extension and the Compose service are already there): a hash per session
  `md:session:<id>` expiring with its `active_until`, and a sorted set per account
  `md:user_sessions:<user id>` scored by `active_until`, whose expired members are dropped as it is
  read.

One test case for the registry's behaviour, run against both (the Redis one against the Compose
service).

### "Keep me signed in"

Symfony's `DoctrineTokenProvider` (`remember_me.token_provider.doctrine: true`), its table
`rememberme_token` created by a migration, in PostgreSQL whatever the registry's storage. Revoking
a session deletes its series. Symfony then also notices a stolen cookie (a series used with an old
token). The signed cookies of before stop working once, at the deploy.

### The page — `/account`, "Your sessions"

- One row per session in use: the device ("Firefox on Linux"), the IP, the workspace (or "System
  console"), started, last active; **This session** on the current one.
- **Sign out** on every other row (`POST /account/sessions/{id}/revoke`, CSRF), and **Sign out all
  other sessions**. A session is the user's own or nothing: another account's id answers 404.
- In every workspace and on the console, like the rest of the account page; the list holds the
  sessions of all of them.

### Clean-up

Records expired or revoked more than **30 days** ago (decision 1 below) are deleted by
`user:sessions:gc`, run every day from cron like the other `*:gc` commands. In Redis they expire on
their own.

## Phases

0. **Persistent "keep me signed in" tokens**: the provider, its migration, the cookie tests.
1. **The registry in PostgreSQL**: the interface, `core.user_session`, the session id in the token,
   start/touch/revoke on sign-in, requests and sign-out; one session per account moved onto it, the
   stamp dropped; `user:sessions:gc`.
2. **The registry in Redis**: the adapter, `SECURITY_SESSION_REGISTRY`, the shared test case.
3. **The page**: the list, signing out one or all of the others, the device label, Italian
   texts; docs/access.md, docs/console.md (`user:sessions:gc`), getting-started.md (the variable).

Each phase on its own branch, after the review of the one before.

## Decided after the review (the user, 2026-11-28, as recommended)

1. **How long the records are kept** after they expire or are revoked: **(Recommended)** 30 days;
   or deleted at once (no history at all).
2. **The device label**: **(Recommended)** a few regular expressions for the common browsers and
   systems, "Unknown browser" otherwise; or a library (`matomo/device-detector`), more precise
   and heavier.
3. **Signing a session out tells it nothing**: at its next request it is on the login page, like
   any other sign-out. **(Recommended)** as such; or a message there ("You were signed out from
   another device").
