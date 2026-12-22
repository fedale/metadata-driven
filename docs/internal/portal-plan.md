# Plan: portal users, signing in to a frontend through the API

Status: **approved** on 2026-12-22 with every recommended option ("Decided" below); phase 0 merged
into `main` on 2026-12-22 ("Phase 0 as delivered"). Asked by the user on 2026-12-22: the
workspace is a back office, and the people it models as objects ("user", "employee", "customer")
should be able to sign in to a **frontend** of their own: a SPA, a mobile app, or another Symfony
application, calling the workspace over its API.

Two answers the user gave, which the plan is built on:

1. **Portal users are always distinct from members.** Whoever signs in to a frontend never works
   in the back office, and a member never signs in to a frontend as such. The same person may
   have both, as two unrelated accounts with their own passwords.
2. **Self-registration is allowed**, not only invitations made from the back office.

The name, kept by the user on 2026-12-22: **portal** (`portal_identity`, `portal:<uuid>`), the
industry's word for outside people reaching their own data (Odoo's, Salesforce's and Dynamics'
"portal users"), whatever the frontend is. `workspace_identity` / `workspace:<uuid>` was
considered and dropped: a member is the workspace's too, and in `core.oauth_*` (which carry a
`workspace_id`) a subject `workspace:…` reads as a workspace's id.

Six phases, each on its own branch, in that order: each one is usable on its own and the next
builds on it.

## What is there already

- **Accounts are global** (`core.app_user`, `core.app_user_profile`): one email for the whole
  installation, a membership (`core.workspace_membership`) per workspace. The `main` firewall signs
  members in with `form_login`, through `UserProvider`.
- **The RBAC is per workspace** (`auth_*` in the workspace's data schema), and an assignment's
  `user_id` is a string: the member's email today.
- **An OAuth 2 authorization server** per workspace (`league/oauth2-server`, `OAuthServer`,
  `PkceAuthCodeGrant`): PKCE S256 on every authorization, public clients and clients with a secret,
  registration by an admin, by RFC 7591 or by a metadata document, refresh tokens that work once.
  Its tables are in `core` with a `workspace_id` and row-level security (`core.oauth_*`); a token's
  subject is `member VARCHAR(180)`, the member's email. Access tokens are **opaque** (`mdo_…`):
  `UnusedSigningKey` says there is no signing key.
- **The REST API** (`/api/v1/`, the `api` firewall, `ApiKeyHandler`) and its principals
  (`ApiKeyUser`, `ApiTokenUser`, `ApiAppUser`): records read and written through the roles, the
  restricted fields and the conditional permissions.
- **Conditional permissions** on rows, fields, validation and presets, with the variables of
  `VariableProviderInterface` (`CURRENT_USER`, `CURRENT_USER.email`, `CURRENT_USER.roles`, `NOW`,
  `TODAY`). `CurrentUserVariables` answers for a `SecurityUser` only: whoever else acts gets null,
  and a rule naming the variable fails for them.
- **Forms** of several objects at once, with `service_fields` that belong to no object (the
  registration form's `terms`), and the `password` field type (a hash, never read back).
- **Password resets and invitations** for members (`core.password_reset`, `core.tenant_invitation`,
  `WelcomeMail`), the mailer and the worker.

What is missing is not a layer but a concept: a record is data, an account is an identity, and
nothing ties the record "Employee #42, Mario Rossi" to whoever signs in as Mario.

## The model

- A **portal identity** is the credentials: an email, a password hash, an active flag, whether the
  email is verified, the last sign-in. It belongs to **one workspace** (decision 2): a customer who
  signs up to `acme`'s portal has no account at `globex`, and none in the back office.
- Each portal identity is **linked to one record** of a **portal object**: the record is the
  person (name, department, address…), the identity only lets them sign in (decision 1). The record
  is managed like any other (grid, import, workflows); the identity is never a field of it, so its
  password is never in a grid, an export, the API or the history.
- An object becomes a **portal object** in its settings: its email field (the one the identity
  takes at invitation and keeps in step), its default role, its self-registration. A workspace may
  have several (customers and employees, decision 3).
- A portal identity's RBAC id is `portal:<uuid>`, never an email: an `auth_assignment` keyed by
  email would collide with a member who has the same address in the same workspace. The same
  string is the subject of its OAuth tokens (`member` holds 180 characters, enough).
- The record is reached as **`$MY_RECORD`**, a new variable for the rules: "Employee is
  `$MY_RECORD`" on a payslip, "Id is `$MY_RECORD`" on the employee itself. For a member, an API
  key or the worker it is null, so a rule naming it fails for them.

Why not a `password` field on the object, as the registration model has: 2FA, sessions,
"keep me signed in", resets, revocation and throttling are built on an identity, and would have to
be built again for every object; and the hash would reach every place a record goes. The
`password` field type stays, for records that keep a secret of their own.

## Phase 0: portal identities

- **The table**: `portal_identity` in the workspace's data schema, next to `auth_*` (decision 2),
  created with the workspace and added to the existing ones by a migration that loops over them
  (as `Version20261113130000` does for the RBAC). Columns: `id` (UUID), `email` (unique, lowercase),
  `password_hash`, `active`, `email_verified_at`, `object`, `record_id` (unique per object),
  `created_at`, `last_login_at`. Plus `portal_password_link` for the links (invitation, email
  verification, reset), stored as hashes and used once, as `core.password_reset` is.
- **A firewall of its own**, `portal`, on `^/portal/`, with its own provider
  (`PortalIdentityProvider`, reading the current workspace's table) and its own `form_login` on
  `/portal/login`. The `main` firewall's provider never sees a portal identity, and this one never
  sees a member: the separation holds by construction, not by a flag a check could forget. Its
  session only lives for signing in and allowing an application (phase 2); the frontend keeps its
  own tokens.
- **The pages**, on the workspace's own host and in its language: sign in, forgot password, set a
  password (invitation and reset), signed out. Their own layout, with no back-office chrome, in
  light and dark.
- **From the back office**, a **Portal access** panel on a portal object's record page, under a
  new permission `admin.portal`: **Give access** (makes the identity from the record's email and
  sends the invitation), **Resend the invitation**, **Deactivate** / **Activate**, **Send a password
  reset**, **Remove access**. The grids of a portal object get a column **Portal access** (none,
  invited, active, deactivated), read from the table, not stored on the record.
- **What follows the record**: deleting the record deletes its identity and revokes its tokens
  (decision 7); changing the record's email field changes the identity's email, and asks for it to
  be verified again.
- Console: `portal:identity:list <workspace> [--object=]`, `portal:identity:invite`,
  `portal:identity:deactivate`, for the system admin.
- Docs: a new guide, `portal.md`; access.md (the permission); the tests (the firewalls refusing
  each other's accounts, an invitation, a reset, a record deleted).

### Phase 0 as delivered (branch `portal_identities`, 2026-12-22)

- **Module `Portal`** (deptrac: MetadataContract, RecordContract, AccessContract,
  PreferenceContract). Three tables in each data schema, `portal_object` (the portal objects and
  their email field: there is no generic settings column on `core.metadata_object`, so the
  setting is the module's own, and needs no change to the Metadata module, packages or MCP),
  `portal_identity` and `portal_password_link`; in `WorkspaceProvisioner::PORTAL_DDL`, added to
  existing workspaces by `Version20261224100000` (a `DO` loop), listed in
  `DataSchema::SYSTEM_TABLES`. `portal_identity.object` cascades on update, so an object renamed
  needs one `UPDATE`.
- **Security**: firewall `portal` (`^/portal(/|$)`), provider `PortalUserProvider`, hasher
  `portal`, `PortalUser` (in Application/Security, as the Api module's users: UI may not see
  Infrastructure). Its identifier is the RBAC id `portal:<uuid>`: fedale/rbac-bundle's voter and
  role injection read `getUserIdentifier()`, so an email would have lent it a same-address
  member's roles (a test covers it). The `api` firewall now names its provider (`app_users`):
  with two providers, Symfony refuses to guess. `RecordLastLogin` checks for a `SecurityUser`.
- **Email verification** is a third kind of link (`PortalLinkKind::Verification`), sent when the
  record's email changes; sign-in does not wait for it in phase 0 (phase 2's tokens will).
- **Two extension points in the Record module**, generic: `RecordPanelsInterface` (a card on a
  record's page, a lazy Turbo frame, tag `app.record_panels`) and `RecordColumnsInterface` (a
  read-only grid column filled once per page of rows, key `x__<name>`, tag `app.record_columns`).
  The card's messages use a flash of their own (`portal_panel`): the page's flashes are shown
  outside the frame.
- **Security review fix** (branch `fix_portal_record_scope`, 2026-12-22): the card and its
  actions now load the record through `RecordFinderInterface::find()` (the member's read
  policies) and check its email field is readable, 404 otherwise; before, `admin.portal` and the
  object readable let a member with a conditional read see or change the access of a row out of
  their scope. And a signed-in member moves a portal record's email only holding `admin.portal`
  (`PortalRecordSync`): the new address takes the sign-in through a reset, so an editor of the
  record could otherwise have taken over its portal account. A pending email verified before it
  takes over (the review's other option) was left for phase 2's "My account".
- Not done, as planned for later: roles and `$MY_RECORD` (phase 1), the history naming a portal
  user (phase 1), "My account" in the portal (phase 2).

## Phase 1: what a portal user may see

- **`$MY_RECORD`** (`PortalUserVariables`, a `VariableProviderInterface`), offered by the rule
  editor on the objects that have a relation to a portal object, and on the portal objects
  themselves (its `Id`).
- **Roles for portal users**: the roles page lists them apart (a role is given to members or to
  portal users, never both, so a back-office role can't reach a frontend by mistake). A portal
  object's default role is given at activation; others from the Portal access panel.
- **The permissions they can't have**: the `admin.*` permissions, `api.tokens` and the workflows'
  are refused on a portal role, in the roles page and in a package's roles.
- **The history** names a portal user as such ("Mario Rossi, portal"), with the linked record as a
  link; `created_by` gets the identity's id with a kind, as the history's author does today for an
  application.
- Docs: access.md (conditional permissions, the variable), history.md; the tests (a portal user
  reading their payslips only, a rule naming `$MY_RECORD` failing for a member).

## Phase 2: OAuth for portal users

- **An application's audience**: `core.oauth_client.audience`, `members` (today's) or `portal`.
  A portal application sends its user to `/oauth/authorize`, which then signs them in through the
  `portal` firewall, not the `main` one. An application is one or the other: a token of one
  audience never opens the other.
- **First-party applications**: an admin may mark an application they registered as the
  workspace's own; its users are not asked to allow it, only to sign in (the usual case of a
  portal: it *is* the workspace's frontend). The others see the allow page, in the portal's layout.
- **The principal**: `ApiPortalUser`, whose identifier is `portal:<uuid>` and whose roles are the
  identity's. The `api` firewall's `ApiKeyHandler` resolves an `mdo_` token of a portal
  application to it. On every request: the identity active and verified, its record still there,
  the application not revoked, the token neither expired nor revoked.
- **`GET /api/v1/me`** answers for a portal user with their identity (id, email) and their record,
  read through their own permissions.
- **Revocation**: deactivating or removing an identity revokes its tokens at once; a portal user
  sees and revokes the applications they allowed from a **My account** page of the portal (their
  email, their password, their applications).
- Docs: api.md (a section "Portal applications"); the tests (a portal token refused by a member
  application's checks and the reverse, the first-party skip, revocation).

## Phase 3: self-registration

- **Per portal object**, off by default: **Let people sign up**, with the **registration form**
  (one of the object's forms: the record's fields, its sections, its service fields), the role
  given, and optionally the email domains allowed (`@acme.com` for employees).
- **The page**: `/portal/register[/<object>]`, linked from the sign-in page when sign-up is on. The
  form is the object's, with the identity's email and password (twice) added by the page, never
  stored on the record. Submitting it makes the record and the identity in one transaction,
  inactive.
- **Verification**: an email with a link (an hour, used once); the identity is active, and the
  record's workflows see a `portal.registered` event, only once it is followed. Records of
  identities never verified are deleted after 7 days by `portal:gc`.
- **Abuse**: a rate limit per address and per email (`portal_register`), the same answer whether
  the email is new or taken (a taken one gets an email saying so, not an error on the page), no
  captcha in the first version (decision 6).
- **Going through an application**: the authorization page offers **Create an account** when the
  application's audience is `portal` and sign-up is on; after verification the user comes back to
  the application's flow.
- Docs: portal.md, forms.md (a form used for registration); the tests (a sign-up, an unverified
  one collected, a domain refused, a taken email).

## Phase 4: OpenID Connect

An application that wants to **sign its user in** (not only call the API) expects OpenID Connect:
another Symfony application, a SPA with an OIDC library. On top of phase 2:

- **Discovery**: `/.well-known/openid-configuration`, next to the authorization server's metadata.
- **The ID token**: a JWT signed with RS256, `sub` the identity's id, `email`, `email_verified`,
  `name` (from the record's fields chosen in the portal object's settings), `nonce`, `auth_time`.
  This needs the signing key that `UnusedSigningKey` says there is none of: one per installation,
  `OIDC_SIGNING_KEY`, rotated with two keys published at once (decision 8). The access tokens stay
  opaque.
- **`/oauth/userinfo`** and **`/oauth/jwks`**; the scopes `openid`, `profile`, `email`.
- **Signing out** of the portal from the application (RP-initiated logout, `end_session_endpoint`),
  to one of the application's registered addresses.
- Members' applications get OIDC too, since it costs nothing more; the `sub` of a member is their
  user id.
- Docs: api.md (OpenID Connect); the tests (an ID token verified against the JWKS, its claims,
  signing out).

## Phase 5: CORS, the portal's look, the recipes

- **CORS** for `/api/` and `/oauth/token`: the origins of the redirect URIs of the workspace's
  portal applications, no wildcard; computed, not configured by hand (no `nelmio/cors-bundle`
  needed for a list that comes from the database).
- **The portal's look**, per workspace (decision 10): name, logo, colours, light and dark; on the
  sign-in, sign-up, allow and account pages and in the portal's emails.
- **Recipes** in portal.md: a Symfony application signing its users in through the workspace (OIDC,
  `knpuniversity/oauth2-client-bundle` and an authenticator of its own, the access token kept in the
  session and refreshed, the API called with `symfony/http-client`); a SPA (code flow with PKCE, the
  tokens in memory); a mobile app.
- **The plans** count portal users apart from members (decision 9).
- Docs: portal.md, workspaces.md (the plans); agents.md if a coding agent needs to know the portal
  exists.

## Decided (the user, 2026-12-22, as recommended)

1. **Where the link lives**: **(Recommended)** on the identity (`object`, `record_id`), with the
   grid's **Portal access** column read from it: the record's table is untouched, and an object
   becomes a portal object without a schema change; or a field type `account` on the record (the
   link visible in exports and the API, but one more field type every part must know about).
2. **Where portal identities are stored**: **(Recommended)** in the workspace's data schema, next
   to its RBAC: they go with the workspace when it is deleted or reset, and no query can mix two
   workspaces' portal users; or in `core` with a `workspace_id` and row-level security, as the OAuth
   tables are.
3. **Portal objects per workspace**: **(Recommended)** several (customers and employees), each
   identity linked to one record of one of them; or one per workspace (simpler pages, but the
   second portal would have to be another workspace).
4. **The sign-in pages**: **(Recommended)** hosted by the workspace, the frontend redirecting to
   them (the password never reaches the frontend, as OAuth 2.1 asks: the password grant is gone);
   or also an endpoint for a first-party frontend to post the password itself (its own pages, a
   weaker model).
5. **2FA for portal users**: **(Recommended)** not in the first version, a later step reusing
   `scheb/2fa-bundle` on the `portal` firewall; or from phase 0.
6. **Against sign-up abuse**: **(Recommended)** email verification and rate limits, no captcha
   (it would mean an external service: Turnstile, hCaptcha, reCAPTCHA); or a captcha, configurable
   per workspace.
7. **When the record goes**: **(Recommended)** its identity goes too and its tokens are revoked;
   and when a portal user deletes their account from **My account**: the identity goes, and the
   record is deleted or anonymised as the portal object's settings say (the workspace decides what
   the GDPR asks of its data); or the record always kept.
8. **The OIDC signing key**: **(Recommended)** one per installation, in the environment, rotated by
   publishing the next key before using it; or one per workspace in the database (each workspace
   its own issuer with its own keys: more isolation, more to manage).
9. **The plans**: **(Recommended)** a separate limit, `portal_users`, unlimited by default; or
   portal users counted with the members.
10. **The portal's look**: **(Recommended)** per workspace; or per application (two frontends of the
    same workspace looking different on the sign-in page).
