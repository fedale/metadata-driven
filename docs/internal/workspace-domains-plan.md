# Plan: a domain of its own per workspace

Status: **approved** on 2026-12-03 with the recommended option of every decision (the first one
of each, "Decisions" below); it starts once the system admins' log is done
([system-admin-log-plan.md](system-admin-log-plan.md)), whose lines it uses.

Phase 0 (storage and resolution) done on branch `workspace_domains`: `core.workspace_domain`
(migration `Version20261203120000`; run `make db` and `make db-test`); `Workspace::$domain` (the
verified one, within the grace period) and `Workspaces::byDomain()`; `WorkspaceDomains`,
`DomainVerifier` (`DnsDomainVerifier`, `FakeDomainVerifier` in the tests), `WorkspaceDomain`,
`DomainState` and `InvalidDomain` in `App\Shared\Infrastructure\Workspace\Domain`;
`HostWorkspaceListener` looks a host outside the base host up as a domain, and redirects a
workspace's subdomain (and the base host, for the default workspace) to its domain;
`workspace:domain:set|verify|remove` (system commands, in the log) and `workspace:domain:check`
(cron, exits 1 when a domain has lapsed). One departure from decision 2: only `GET` and `HEAD`
redirect; the other methods are still served on the subdomain rather than answering 404, so a
webhook or a form posted to the old address keeps working (a redirect would turn a `POST` into a
`GET`); and the redirect is a 302, not a 301, and stops while the domain's record is missing
(within the grace period the domain still answers, the subdomain no longer sends there): it
carries the links' tokens to a host the installation doesn't control, which a lapsed domain may
have changed hands, and a browser would keep a 301 after the domain's removal. Merged into
`main` on 2026-12-03.

Phase 1 (links) done on branch `workspace_domain_links`: `HostWorkspaceUrls::ofWorkspace()`
returns `https://<domain>/…` for a workspace whose domain is verified and not failing (the
subdomain while its record is missing, as the redirect); `WorkspaceLinks` goes through
`WorkspaceUrls`. No migration. The webhooks' addresses are left to the request's host: on the
domain once the admin is redirected there, and a webhook given on the subdomain keeps working.
Merged into `main` on 2026-12-04.

Phase 2 (the console and TLS) done on branch `workspace_domain_console`: the port moved to
`App\Shared\Workspace` (`WorkspaceDomains`, `WorkspaceDomain`, `WorkspaceDomainState`,
`InvalidWorkspaceDomain`; `DbalWorkspaceDomains` implements it), so the console's UI reaches it;
the **Domain of its own** section of a workspace's console page (`ConsoleDomainController`,
`workspace.domain_set|verified|removed` in the log, refusals with their reason); the ask endpoint
(`DomainAllowedListener`, priority 41, above the workspace's resolution and the firewall) and the
Caddy example; the notice: `WorkspaceDomainFailing`, raised by `verify()` once when a verified
domain's record goes missing, notified to the workspace's super admins by `DomainFailingNotice`
(Admin Application, now allowed `NotificationContract`). One departure: the daily check is run by
cron, as the `*:gc` commands, not by the Scheduler. No migration. The plan is complete.

## Goal

A workspace answers on a domain of its own (`crm.acme.com`) as well as on `<slug>.<base host>`.
Its links (emails, invitations, the workspace switcher, the webhooks' addresses shown on a
workflow) use that domain once it is verified. The system console stays on
`console.<base host>` only.

## What exists

- `HostWorkspaceListener` (priority 40, above the firewall) turns the host into a slug: a single
  label under `WORKSPACE_BASE_HOST`, or the default workspace for any other host. A suspended or
  unknown workspace is a 404 before a session is loaded.
- Two places build a workspace's host: `HostWorkspaceUrls::ofWorkspace()` (the `WorkspaceUrls`
  port: emails, invitations, notifications) and `WorkspaceLinks` (the top bar's switcher), each
  with `slug.'.'.baseHost`.
- Sessions and remember-me cookies are per host, and bound to their workspace's id
  (multi-tenancy, 2026-11-13), so a new host needs nothing there: a user signs in on it as on a
  new subdomain.
- `framework.trusted_hosts` isn't set. Mail goes out as `noreply@<base host>`.
- TLS is the web server's business; nothing in the application knows about certificates.

## Decisions

Each with the recommended option first.

1. **How many domains per workspace.**
   - **One** (recommended): a column on the workspace, or a one-row-per-workspace table. Covers
     "our CRM on our domain"; a second one can come later without changing the resolution.
   - Several, one primary: more UI (a list, a primary flag) for a case nobody asked for.
2. **What the subdomain does once a domain is verified.**
   - **Redirects to the domain** (recommended, 301 for GET, 404 for anything else): one host, so
     one session and one set of cookies per workspace; the old links keep working.
   - Both answer: two sessions per user, and links in either form.
3. **Proof that the domain belongs to the workspace.**
   - **A DNS TXT record** (recommended): `_md-verify.<domain>` holding a token shown on the
     console; checked with `dns_get_record()` when the admin asks, and again every day
     (`workspace:domain:check`, on the scheduler). A domain whose record is gone stops answering
     after a grace period (7 days), with a notice to the workspace's super admins.
   - Only a CNAME to the base host: proves where the traffic goes, not who asked; anyone could
     point a domain at us and claim it for their workspace.
   - No proof (a system admin's word): simplest, but a typo hijacks someone else's name in our
     links.
4. **Who sets it.**
   - **The system admin, on the console** and with commands (recommended): it touches the web
     server (TLS) and possibly the plan. A workspace admin page can follow.
   - The workspace's own admins too, gated by the plan (`plans.yaml`: `custom_domain: true`).
5. **TLS.**
   - **An "ask" endpoint for on-demand certificates** (recommended): `GET /_domain-allowed?domain=…`
     on the base host answers 200 for a verified domain and 404 otherwise, which is what Caddy's
     `on_demand_tls { ask … }` (and Traefik's equivalent through a plugin) calls before issuing a
     certificate. The application never touches certificates; the guide shows the Caddy config.
   - Nothing in the application: the operator adds each certificate by hand.

## Not part of this plan

- Mail from the workspace's domain (its own sender and DKIM): notifications-plan.md lists it
  apart; the sender stays `noreply@<base host>`.
- The scheme and port of a link (`HostWorkspaceUrls` reads them from the request): still the
  user's open call in status.md. A custom domain makes the request's port wrong more often (a
  link built on `localhost:8000` for `crm.acme.com`), so this plan builds a domain's links as
  `https://<domain>/`, with no port; the subdomains keep today's behaviour.

## Phases

### Phase 0: storage and resolution

- Migration: `core.workspace_domain (workspace_id PK/FK, domain UNIQUE, token, verified_at,
  last_checked_at, failing_since)`; the domain kept in lower case, punycode for an IDN.
- `Workspace` gains `?string $domain` (verified only); `WorkspaceRegistry::byDomain()`.
- `HostWorkspaceListener`: a host that is no subdomain of the base host is looked up as a domain
  first, then falls back to the default workspace as today. A verified domain never resolves to
  the console. With decision 2, a workspace's subdomain redirects to its domain.
- Refused as a domain: the base host, anything under it, an IP address, `localhost`.
- `WorkspaceDomains` (Shared Infrastructure): set, verify, remove; the DNS check behind a port
  (`DomainVerifier`), so the tests use a fake.
- Commands: `workspace:domain:set <slug> <domain>` (prints the TXT record),
  `workspace:domain:verify <slug>`, `workspace:domain:remove <slug>`, `workspace:domain:check`.

### Phase 1: links

- `HostWorkspaceUrls::ofWorkspace()` returns `https://<domain>/…` for a workspace with a verified
  domain; `WorkspaceLinks` goes through `WorkspaceUrls` instead of building hosts itself (one
  place, not two).
- The links already sent (invitations, password resets) keep working through the redirect.

### Phase 2: the console and TLS

- The workspace's console page: the domain, the TXT record to create, **Verify**, **Remove**,
  and the state (pending, verified, failing since…).
- The ask endpoint (decision 5) and the Caddy example in workspaces.md.
- The daily check on the scheduler, the notice to the super admins when a record goes missing.

Each phase on its own branch, with its tests (resolution, redirect, refused domains, verification
through the fake verifier, links) and its docs: workspaces.md, console.md, status.md.
