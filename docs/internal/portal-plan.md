# Plan: portal users, signing in to a frontend through the API

Status: **approved** on 2026-12-22 with every recommended option ("Decided" below); phase 0 merged
into `main` on 2026-12-22 ("Phase 0 as delivered"). Phase 0b (one portal per object, login
fields, a password given by the admin) added and decided on 2026-12-22, done on branch
`portal_per_object` ("Phase 0b as delivered"), waiting for review. The content
reached by portal users stays in the frontend applications, over the API: no data pages in the
portal itself for now (the user, 2026-12-22). Asked by the user on 2026-12-22: the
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

Seven phases (0, 0b, 1 to 5), each on its own branch, in that order: each one is usable on its
own and the next builds on it.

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
- **Second review fix** (branch `fix_portal_listener_order`, 2026-12-22): `PortalRecordSync`'s
  check runs last of `RecordWriting`'s listeners (priority -1000), on the values the write will
  store: a workflow run before the write may set the email, and was not checked when it ran
  after. A workflow run queued after a write runs with no one signed in and may move the email:
  the workflow's author decided it, as for every record permission.
- Not done, as planned for later: roles and `$MY_RECORD` (phase 1), the history naming a portal
  user (phase 1), "My account" in the portal (phase 2).

## Phase 0b: one portal per object, login fields, a password given by the admin

Asked by the user on 2026-12-22, after phase 0: the people of several objects ("user", "employee",
"custodian") each sign in **separately**; they sign in with **one or more unique fields** of
their record (a username, a phone, a tax code, the email); and an admin may **type their first
password**, as for members (docs/internal/user-creation-plan.md).

#### A member's verified address (branch `member_email_verified`, 2026-12-23)

- `core.app_user.email_verified_at` (migration `Version20261231100000`): the first time the
  member followed a link mailed to the address alone, a password reset's, in
  `UserManager::resetPassword()`.
- **Security review fix** (branch `fix_member_email_verified_review`, migration
  `Version20261231110000`): the first version counted the invitation's link and the welcome link
  too, but both are shown to the admin who made them (for an address receiving no mail), so an
  admin could have a member's `email_verified` say true for an address no one proved. Now only a
  reset verifies; the second migration computes the date again from the used reset links
  (`app_user_password_reset.kind = 'reset'`).
- `Profile::$emailVerified` carries it to the Api module; `OidcClaims` uses it for a member's
  `email_verified` (it was always `false`).
- The change of email (below) sets the date to the change's: the link went to the new address.

### Personal tokens revoked on a password reset (branch `revoke_tokens_on_reset`, 2026-12-23)

- A member's password reset through a link (`AccountPasswordChanged::$reset`) revokes their
  personal API tokens in every workspace (`ApiKeyManager::revokeOwnedBy()`, in
  `ForgetGrantsOnNewPassword`); they stay listed, revoked. A reset is how an account is taken
  back, and a token made by whoever held it would go on acting for the member.
- A password changed after the current one keeps them (the member was signed in), as the user
  decided for the first version.

### A portal object's variable renamed with it (branch `rename_portal_variable`, 2026-12-23)

- `MyRecordFollowsItsObject` (Portal) listens to `PortalObjectRenamed` and calls
  `RecordPoliciesInterface::renameVariable()`, which rewrites every policy of the workspace: the
  row condition, the validation and the presets. `RuleVariableNames` (Rule contract) renames a
  variable in a rule, as a subject or a value; a field or a literal of the same text stays.
- In the rename's transaction: a condition never names a variable the portal no longer defines.

### A member's change of email (branch `member_email_change`, 2026-12-23)

- On the account's security page: the new address and the current password
  (`UserManager::requestEmailChange()`, the password change's limiter), a link mailed to the new
  address (`core.app_user_email_change`, migration `Version20261231120000`, a day, once), the
  same answer when the address is taken (no link). The link's page posts to change
  (`confirmEmailChange()`): the email changes, verified; sessions, remember-me cookies and trusted
  devices end; `AccountEmailChanged` is dispatched in the transaction; a notice goes to the old
  address.
- Listeners moving what is kept by email, in every workspace: the RBAC assignments
  (`MoveAssignmentsToNewEmail`, Admin, through the RBAC manager), the core tables with one UPDATE
  each in the system session (`Move*ToNewEmail` in Api, Package, Assistant, Notification, Record,
  Workflow, User: keys and personal tokens, OAuth clients' maker, drafts, conversations,
  notifications, record history and imports, workflow versions, runs, workflows, secrets,
  webhooks, invitations). The OAuth grants are forgotten (`ForgetGrantsOnNewEmail`): their tokens
  carry the old address, inside the encrypted refresh tokens too.
- Left as they are: emails typed in workflow definitions, record values copied from
  `$CURRENT_USER.email`, the system admins' log (an audit), messages already queued.
- Not done: a change made by an admin or at the console.
- **Security review fix** (branch `fix_member_email_change_review`, 2026-12-23): a pending
  request outlived a new password, so whoever had typed the password could still take the
  account by their link after its owner changed it; now a password changed or reset, the account
  deactivated, or a new request cancel it, and the old address is told of every request. The
  confirmation cancels the password links pending (mailed to the old address). Whether the address
  was taken no longer shows: the previous request goes either way, the same mails go to the old
  address, a mail failure is logged and the answer is the same. The confirmation page asks for no
  sign-in: the request did (session and password), and asking again would stop no one who had
  both.

## Decided (the user, 2026-12-22)

1. **One portal per portal object, always** (no shared sign-in across objects): its own pages,
   its own login fields, its own uniqueness. The same person may be a customer and an employee,
   with two identities and two passwords. Chosen over an optional shared sign-in, which would
   need every login value unique across objects.
2. **The email stays required**, as the channel of the links (invitation, reset, verification):
   there is no SMS provider. The login fields are on top of it.
3. **Login fields**: chosen per portal object among its **unique** fields; the email field is one
   by default and may be unticked.
4. **A password typed by the admin**, as for members: the card's **Give access** offers both, a
   link (today's invitation) or a password typed or **generated** (`password_generator`
   controller, `crypto.getRandomValues()`, with a copy button), which the person **must change
   at their first sign-in**.

### Design

- **Addresses**: every portal page moves under its object, `/portal/<object>/login`, `/portal/<object>`
  (home), `/portal/<object>/logout`, `/portal/<object>/password/forgot`,
  `/portal/<object>/password/change`. `<object>` is the object's name, as in `/o/<object>`: renaming
  the object moves its portal (a redirect from the old name is not kept, as for `/o/`).
  `/portal/link/<token>` stays global (the token names its identity), in the identity's portal's
  layout. `/portal/login` with no object goes to the only portal object's login, or lists them
  when there are several (their plural labels, nothing else).
- **One firewall still**, `portal`; `form_login` gives way to a `PortalLoginAuthenticator`
  (`AbstractLoginFormAuthenticator`) that reads `<object>` from the route and loads by (object,
  login value). `PortalUser` carries its object; a request to another object's portal sees no one
  signed in there (its login page), so an employee's session never opens the custodians' pages.
  One session per browser: signing in to a second portal signs out of the first (one firewall,
  one token), said on the login page of the other.
- **Uniqueness per object**: `portal_identity`'s `unique(email)` becomes `unique(object, email)`;
  `PortalAccess::assertEmailFree()` and the record sync check within the object.
- **Login fields**: `portal_login_field (object → portal_object ON UPDATE/DELETE CASCADE, field,
  position, PK(object, field))`, filled with the email field at activation. The eligible fields:
  unique (`isUnique`), of type text, email, tel or number. Signing in looks the value
  up in the record table, never in a copy (`RecordFinderInterface::findBy()` per login field, in
  order, trimmed, case-insensitive for text and email), then the identity of the record found.
  Two login fields matching two different records (a username equal to another record's phone)
  refuse the sign-in with the usual error, and the settings page warns about it. A login field
  renamed follows (the field-rename listener); purged or made non-unique, it leaves the list
  (the email field comes back when none is left). The login page labels the box with the
  fields' labels ("Username, phone or email").
- **Throttling**: the login limiter's key becomes the object and the value typed.
- **A password typed by the admin**: `portal_identity.password_change_required`
  (`BOOLEAN NOT NULL DEFAULT false`), true when the admin types it; the identity is then Active at
  once (no invitation mailed; the admin hands the password over). The card gets **Set a password**
  for an existing identity too (the other sessions end, as on a change). A listener on the
  `portal` firewall (as `RequirePasswordChange` does for members) sends such an identity to
  `/portal/<object>/password/change`, which asks the current password and the new one twice (12
  characters at least) and clears the flag; a link (reset, invitation) clears it too. The admin's
  password is never logged, mailed nor shown again; the console gets `portal:identity:invite
  --password` (asked hidden, never an argument).
- **Later phases follow**: phase 2's application is bound to **one portal object**
  (`core.oauth_client.portal_object`, null for members' applications) instead of an audience
  `portal`, and its authorization signs in through that object's portal; phase 3's sign-up is
  `/portal/<object>/register`; phase 5's look stays per workspace, with the object's label on the
  pages.
- **Migration**: the loop over the data schemas, as `Version20261224100000`: the unique index
  changed, the new column, the new table filled with each portal object's email field.
- Docs: portal.md (the addresses, the login fields, the typed password), console.md; the tests
  (two portals refusing each other's sessions, the same email in two objects, signing in with a
  tax code, an ambiguous value refused, the forced change, a link clearing it).

### Phase 0b as delivered (branch `portal_per_object`, 2026-12-22)

- **Migration `Version20261225100000`** (the same `DO` loop): `uniq_portal_identity_email` on
  (object, email), `portal_identity.password_change_required`, `portal_login_field`; in
  `WorkspaceProvisioner::PORTAL_DDL` and `DataSchema::SYSTEM_TABLES`.
- **Login fields**: not filled at activation as planned: none chosen means the email field
  (`PortalObject::signInFields()`), so existing portal objects need no data migration. The email
  field is offered whether unique or not (it is matched through the identities' own addresses,
  unique per object); another field must be unique, of type text, email, tel or number. Matching:
  the email field ignoring case, the others **exactly as stored**, trimmed (the plan said
  case-insensitive for text: the record store compares as text, and a case-insensitive lookup
  would need a new index per field). There is no field-uniqueness event: a field made non-unique
  is skipped at sign-in (`RecordUniqueValues` answers null), not dropped from the list.
- **A new Record contract**, `RecordUniqueValuesInterface::idOf()`: the record of a unique value
  with no read scope, for the system's own lookups only. The sign-in can't use
  `RecordFinderInterface::findBy()`: it applies the reader's scope, and a portal user signed in
  to another portal is a reader with no permission.
- **Security**: `form_login` replaced by `PortalLoginAuthenticator` (also the entry point), the
  badge identifier `<object>/<value>` (`PortalLogin`), so the login throttling counts per portal
  and value. `PortalRequestGuard` (kernel.request, priority 4) keeps a session to its portal and
  sends a password to change to `/portal/<object>/password/change`; `PortalLogoutTarget` leads a
  sign-out back to the portal's sign-in. The three are in `UI/Security`: they're HTTP concerns,
  and the change-password controller signs the session in again with the authenticator (UI may
  not see Infrastructure).
- **The ambiguity warning** is the settings page's help text, not a computed check of the values
  shared between login fields.
- **Security review fix** (branch `fix_portal_signin_review`, 2026-12-22): the current password
  asked by the change page is limited as the members' is (`password_change`, five a quarter of an
  hour, key `portal:<id>`); and a login field of a record with access, as its email, changes only
  with `admin.portal` (`PortalRecordSync`). A login value equal to another identity's is not
  refused on write: it signs no one in (PortalSignIn), which the settings page says.
- **Not guarded**: an object renamed to `login` or `link` after it became a portal object (no
  listener can refuse a rename); its portal is then unreachable until renamed again.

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

### Phase 1 as delivered (branch `portal_roles`, 2026-12-23)

- **The audience of a role**: `RoleAudience` (Access contract), Members or Portal, set at
  creation and never changed. Stored in the module's own table `auth_role_audience` (one row
  per portal role, FK to `auth_item` with ON DELETE CASCADE; no row means a members' role), not in
  `auth_item.data`: fedale/rbac-bundle caches its items, its cache invalidation is private, and it
  has no writer for an item's data. Migration `Version20261226100000` (the same `DO` loop) adds it
  and `portal_object.default_role`; in `WorkspaceProvisioner` and `DataSchema::SYSTEM_TABLES`.
- **`WorkspaceRoles`**: `roles()` stays the members' roles (every existing caller keeps its
  meaning: the members page, packages, MCP, workflows, API keys); `roles(RoleAudience::Portal)`
  and `roles(null)` (all) are new, with `audienceOf()`. A portal role refuses any permission that
  isn't a record's or a field's (`RoleAudience::allows()`); child roles and `setRoles()` stay
  within one audience, the user's being `RoleAudience::of($identifier)` (`portal:` prefix).
  `ActingPrincipal::isMember()` is false for a portal identifier. A rename and a delete dispatch
  `RoleRenamed` / `RoleDeleted` (Access contract events) inside the transaction; `PortalObjects`
  follows them on `default_role`.
- **Packages** make members' roles only (`createRole()` defaults to Members): nothing to refuse.
- **Default role and roles of an access**: on the object's portal settings and on the Portal
  access card; both offer the portal roles the member could grant (`canGrant()`), and keep one
  they couldn't as it is, as the members page does. `PortalAccess::give()` gives the default role
  (skipped if it is no portal role any longer), `remove()` revokes everything of the identity.
- **`$MY_RECORD.<object>`**, one variable per portal object, instead of a single `$MY_RECORD`:
  record ids are unique per object only (integer keys repeat), so a single variable would let an
  employee whose id is a customer's read that customer's rows. Offered by the rule editor on
  every object (`RecordRuleSchema` offers every variable everywhere), not only on those with a
  relation to the portal object as planned. Its value is `PortalUser::getRecordId()` (new) when
  the user signed in to that object's portal, else null (the rule fails). The list depends on the
  workspace: `RuleVariables` no longer gathers once per service, it asks the providers on each
  call; `PortalUserVariables` keeps its list per workspace and resets per request.
- **The history** names a portal user by their record (`RecordActorLabelInterface`, a new Record
  contract, tagged; `RecordActors` asks the providers; `PortalActorLabels` implements it), through
  `RecordLookupInterface::labels()`, so only within the reader's read scope. Used by the History
  panel, the workspace's history grid (its filter still matches the identifier) and the API
  (`actorLabel`, next to `actor`). **`created_by` is not written** by anything today, so nothing
  was done there.
- **Security review fix** (branch `fix_portal_role_grant`, 2026-12-23): handing over an access
  (giving it, by invitation or with a password; setting its password; moving its email or a login
  field) needs every portal role it gives to be grantable by the member
  (`PortalAccess::mayHandOver()`, `canGrant()`); no one signed in (console, a queued workflow) is
  exempt. Without it, a member holding `admin.portal` reached the records of a richer default role
  through a password they typed.
  A second fix (`fix_portal_handover_items`) counts everything assigned to the identity
  directly (`assignmentsOf()`), a permission given with `rbac:assign` included, not its roles only.
- **Not done**: no console option for the default role or the roles of an access; a portal object
  renamed left the conditions naming `$MY_RECORD.<old name>` failing (fixed after the plan, see
  "A portal object's variable renamed with it"). The roles had no effect until phase 2.

## Phase 2: OAuth for portal users

- **An application's audience**: `core.oauth_client.portal_object`, null for members' (today's)
  or one portal object (phase 0b). A portal application sends its user to `/oauth/authorize`,
  which then signs them in through that object's portal, not the `main` firewall. A token of
  members never opens a portal, nor one portal's another.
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

### Phase 2 as delivered (branch `portal_oauth`, 2026-12-23)

- **Migration `Version20261227100000`**: `core.oauth_client.portal_object` (by name, no foreign
  key can reach the data schema; followed on rename through `PortalObjectRenamed`, a Portal
  contract event) and `first_party`. Only an admin's registered application can be a portal's
  (`OAuthApps::register()`); registering one needs `admin.portal` on top of `admin.api`;
  first-party is refused for a members' application (they keep their consent page).
- **A Portal contract** (new): `PortalIdentitiesInterface` (`active()`, `objects()`,
  `OBJECT_REQUIREMENT`), `PortalIdentityView`, `PortalPrincipalInterface` (implemented by
  `PortalUser` and `ApiPortalUser`; `PortalUserVariables` reads it, so `$MY_RECORD` works over the
  API), events `PortalAccessEnded` (deactivated, removed, record or object deleted) and
  `PortalObjectRenamed`. Api depends on PortalContract.
- **The authorization page**: `/oauth/authorize` is now `PUBLIC_ACCESS`. It looks the client up
  in the database only (never fetching a metadata document for an anonymous request) and sends a
  portal's application on to `/portal/<object>/oauth/authorize` (portal firewall, so its sign-in
  and its target path); otherwise it denies until `ROLE_USER` (the main entry point, or the second
  factor). The portal page shows the consent in the portal layout, or completes at once for a
  first-party client.
- **Who may allow**: `OAuthMembers::allowed(identifier, ?client)`: a portal identifier needs an
  active identity of the client's portal object; a member, a members' client. Checked at consent,
  code exchange and refresh (`finalizeScopes`, which also drops `model:write` for a portal client)
  and on every request (`OAuthApps::authenticate`).
- **The principal**: `ApiPortalUser` (identifier `portal:<uuid>`, roles `rolesOf()`, so portal
  roles; `changesModel()` false). `ApiKeyHandler` builds it for a portal client's token. The MCP
  endpoint refuses it (403): the tools are the back office's.
- **Not as planned**: the identity must be active, not also verified (as the portal's own sign-in);
  `/api/v1/me` gives the record's id and its `href` rather than the record read (the Api module
  doesn't depend on the Record module; the frontend reads it through the records API); "My account"
  is an **Applications** page on the portal (`/portal/<object>/applications`), the email and the
  password being on the portal's home already. A sign-in that first has to change a given
  password lands on the portal's home afterwards, not back on the authorization request.
- **Security review fix** (branch `fix_portal_oauth_review`, 2026-12-23): marking an application
  as the workspace's own needs a super admin (`canGrant(ROLE_SUPER_ADMIN)`, in `OAuthApps::register()`):
  allowed without consent, it acts with every portal role its people hold. And a new password (set by
  an admin, changed, chosen through a link) deletes the identity's grants (`PortalPasswordChanged`,
  a Portal contract event), as a reset is how an account is taken back.
- **Also fixed on the way**: a record deleted now removes its identity through
  `PortalAccess::remove()` (its roles revoked, its tokens deleted), and an object purged removes
  its identities one by one first; before, the rows went and the RBAC assignments stayed.

## Phase 3: self-registration

- **Per portal object**, off by default: **Let people sign up**, with the **registration form**
  (one of the object's forms: the record's fields, its sections, its service fields), the role
  given, and optionally the email domains allowed (`@acme.com` for employees).
- **The page**: `/portal/<object>/register` (phase 0b), linked from the sign-in page when sign-up is on. The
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

### Phase 3 as delivered (branch `portal_signup`, 2026-12-23)

- **Nothing is made before the address is confirmed** (the plan made the record and an inactive
  identity at once, deleted after 7 days if never verified): the form's data waits as posted in
  `portal_signup` (data schema; the SHA-256 of the link's token, unique per object and email,
  expiring after a day), and confirming saves the form and makes the identity,
  active and verified, in one transaction. So an address never confirmed leaves no record in the
  grids, takes no unique value and runs no workflow; the `portal.registered` event the plan gave
  the workflows is the record's own `created` workflows, run on confirmation. `portal:gc` deletes
  the expired sign-ups (in `docker/crontab`). Signing up again replaces the one waiting.
- **Migration `Version20261228100000`** (the same `DO` loop, quoting its `DEFAULT '[]'` for
  `format()`): `portal_object.signup_form`, `signup_role` (followed on a role renamed or deleted,
  as `default_role`), `signup_domains` (JSONB list) and `portal_signup`; in
  `WorkspaceProvisioner::PORTAL_DDL` and `DataSchema::SYSTEM_TABLES`.
- **The form is saved as the system** (no one signed in: no record permission, no field
  restriction), the form being what the workspace lets strangers fill. Hence, in
  `PortalSignups`: a sign-up form is rooted at the portal object, asks for its email field (the
  identity's address is the record's: the page adds no email box; the password is asked on the confirmation's page), and
  holds no relation, many-to-many or file field in any node (a stranger would pick among records
  they may not see, or upload); opening the sign-up with it needs the member to hold the create
  permission on every object of the form, and a sign-up role they change must be grantable
  (`canGrant()`), both checked server-side. A form changed since and no longer fit closes the
  sign-up (the settings page warns); forms have no rename or delete event to follow.
- **A sign-up role of its own** (the plan's "the role given"), not the default role: strangers
  usually get less than the accesses the back office gives.
- **Two Record contracts**, to keep the Portal module off the Record module's UI:
  `FormRecordManagerInterface::check()` (the save's validation, writing nothing) and
  `FormSheetsInterface` (`input()`: the posted data through the sheet's controls; `render()`: the
  controls as HTML, with the errors). It returns HTML rather than a Symfony form: a contract may
  not depend on the framework (deptrac). The sheet has no CSRF token of its own (the page's
  password form carries it), so the data stored can be submitted again on confirmation.
- **Taken addresses**: an identity of the portal with the address, or a record holding it in a
  unique email field (whose uniqueness error would otherwise tell), get a mail
  (`portal_signup_taken`, the way to "Forgot your password?") and the same answer as a new one.
  A username or another unique value already taken is still reported on the page, as a form's
  error: it says a record has it, not that an account does.
- **Limits**: `portal_signup_email` (three a quarter of an hour per portal and address) and
  `portal_signup_ip` (ten an hour), both taken before anything is looked up, once the password
  form is valid.
- **Through an application**: the portal's sign-in page links to the sign-up when it is open;
  confirming signs the identity in with `PortalLoginAuthenticator`, whose answer goes on to the
  target path the portal firewall saved (the authorization waiting), in the same browser. The sign-up
  pages are public routes of `PortalRequestGuard` (someone signed in to another portal may sign up
  here).
- **Security review fix** (branch `fix_portal_signup_review`, 2026-12-23): the password is chosen
  on the confirmation's page, not on the sign-up (account pre-hijacking: someone signing up with
  another's address chose the password of the account its owner confirmed); `portal_signup` keeps
  none (`Version20261228110000` drops the column). A taken address goes through the same checks
  of the form as a new one, but the email field's (the answer told it otherwise). Opening the
  sign-up, or changing its form, domains or role, needs the role grantable (a role kept from
  before was not checked when reopening). A password field, in the fields or the service fields,
  makes a form unfit (it would wait unhashed in the sign-up's data).
- **Not done**: no console command for the sign-up settings; the sign-up pages use the portal's
  narrow card (a long form scrolls); no captcha (decision 6).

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

### Phase 4 as delivered (branch `portal_oidc`, 2026-12-23)

- **Keys**: `OIDC_SIGNING_KEY` and `OIDC_PUBLISHED_KEY` (a PEM, or a PEM file's path; `env(...)`
  parameters defaulting to empty, so OpenID Connect is off until a key is set). `IdTokenSigner`
  (Application) and `OpensslIdTokenSigner` sign RS256 with ext-openssl: no JWT library added
  (`lcobucci/jwt` is only a transitive dependency). The `kid` is the JWK thumbprint (RFC 7638).
  `oidc:key:generate` writes a new key (0600). The test keys are in `tests/Support/oidc`, set by
  `phpunit.dist.xml`.
- **Scopes**: `OidcScope` (`openid`, `profile`, `email`), accepted by `OAuthRepositories` only
  while a key is set, and listed in the metadata and the registration's answer then. A token of an
  API scope implies `records:read`, as before; one of OpenID Connect's alone calls no API (see the
  review fix below).
- **The nonce**: the authorization page passes it (255 characters at most) to
  `completeAuthorization()`; `OidcExchange`, a request-scoped holder, carries it through
  league/oauth2-server to `persistNewAuthCode`, which keeps it in `core.oauth_auth_code.nonce`
  (`Version20261229100000`). At the exchange, `finalizeScopes()` (given the code's id) notes the
  exchange and its nonce.
- **The ID token**: `IdTokenResponse` (league's `BearerTokenResponse`, its `getExtraParams()`)
  adds `id_token` to a code's exchange with `openid`, never to a refresh. `OidcClaims` builds it:
  `sub` a member's user id or a portal identity's id; `name` the member's first and last name, or
  **the record's label** for a portal user (not "fields chosen in the portal object's settings":
  the label is how the workspace names a record already, and it needs no new setting);
  `email_verified` false for a member (see the review fix below), the identity's verified date for a portal user; `auth_time`
  the identity's last sign-in, none for a member (not in their profile; required only with
  `max_age`, unsupported). Five minutes of validity.
- **Endpoints** (`OidcController`): `/.well-known/openid-configuration`, `/oauth/jwks`,
  `/oauth/userinfo` (in the `oauth` firewall; user info goes through `AuthorizationServer::
  userInfo()`, which checks the token as the API's door does), and `/oauth/logout` (main
  firewall, public) sending a portal's application on to `/portal/<object>/oauth/logout` (portal
  firewall, public, and a public route of `PortalRequestGuard`) with a 307. The hint is checked
  against the published keys and the issuer, its expiry ignored; the person is signed out
  (`Security::logout(false)`) only when its `sub` is theirs; `post_logout_redirect_uri` must be
  one of the application's redirect URIs.
- **Contracts**: `PortalIdentityView` gained `emailVerified` and `lastLoginAt`;
  `PortalIdentitiesInterface::name()` reads the record's label; `OAuthApps::known()` finds an
  application without fetching a metadata document.
- **Security review fix** (branch `fix_oidc_review`, 2026-12-23): a token of OpenID Connect's
  scopes alone got `records:read` added after the consent page, which hadn't listed it; now only
  an API scope implies it, and the API's door (`ApiKeyHandler`) refuses an application token
  holding no API scope. A member's `email_verified` was always true, though an account made with
  an admin's password proved no address: now false, until the accounts record a verification.
- **Not done**: `prompt`, `max_age`, `acr_values`, the `claims` parameter, pairwise subjects,
  front- or back-channel logout; a member's `auth_time`.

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

### Phase 5 as delivered, CORS (branch `portal_cors`, 2026-12-23)

- `ApiCors` (Api, Infrastructure/Http): the preflight answered at priority 33 (after the workspace
  from the host, 40; before the router, 32, whose routes take no OPTIONS, and the firewall, 8),
  any origin a 204, the allowed ones with the CORS headers; the answers of `/api/`,
  `/oauth/token` and `/oauth/revoke` get `Access-Control-Allow-Origin` (the origin itself) and
  `Vary: Origin`. Not `/mcp`: its clients aren't browsers.
- `OAuthApps::corsOrigins()`: the origins of the redirect URIs of the live **portal** applications
  (`OAuthStorage::portalRedirectUris()`), one query per request that needs it; none with the
  applications off. The members' applications open none (anyone may register one).
- Docs: api.md, "CORS". Tests in `PortalOAuthTest`.

### Phase 5 as delivered, the portal's look (branch `portal_look`, 2026-12-23)

- Most of it was there: the portal's layout (`portal/_layout.html.twig`) already drew the
  workspace's branding (style, colour, logo, background, light and dark) on every portal page,
  the consent page included. Per workspace, as decision 10 chose: nothing to add to the settings.
- Added: the foreground picture and the public note on the portal's sign-in and sign-up
  (`sign_in` set by the page), as on the back office's sign-in; the workspace's colour in every
  email (`email/_button.html.twig`, the band on top of the card in `email/base.html.twig`), the
  members' too, the text on it white or black as `Branding::textColor()` says. No logo in the
  emails: the layout carries no image (clients block them, and the files are served per host).
- Docs: settings.md (Branding), portal.md. Test: `PortalLookTest`.

### Phase 5 as delivered, the recipes (branch `portal_recipes`, 2026-12-23)

- In a file of their own, `docs/portal-recipes.md` (portal.md is the reference; the recipes are
  long), linked from portal.md and docs/README.md.
- **Symfony**: `league/oauth2-client`'s `GenericProvider` with PKCE S256 rather than
  `knpuniversity/oauth2-client-bundle` (one dependency less, the same provider underneath), a
  custom authenticator on the callback, the user from `/oauth/userinfo` (the code exchanged over
  TLS by the server: no signature to check), the token in the session and refreshed by one
  service, the sign-out through `/oauth/logout`.
- **SPA**: `oidc-client-ts`, tokens in memory, the refresh's single use across tabs, CORS.
- **Mobile**: AppAuth, https redirect URIs (Universal Links, App Links): custom schemes aren't
  accepted by `RedirectUris`. A note in api.md's CORS said otherwise, corrected (a loopback
  address does open its origin, port included).

### Phase 5 as delivered, the plans' portal users (branch `portal_users_limit`, 2026-12-23)

- `Plan::$portalUsers` (`portal_users` in plans.yaml, `~` in every shipped plan: decision 9's
  "unlimited by default"), read by `ConfiguredPlans`. There was no members' limit to keep them
  apart from: the members are simply never counted.
- `PortalUserLimit` counts every identity (`PortalIdentityRepository::count()`), invited, active
  or deactivated: a deactivated one may be activated again without a check. Checked in
  `PortalAccess::give()` (`portal.access.plan_full`, the limit named), and in
  `PortalSignups::register()` and `confirm()`, told as `portal.signup.closed` (a stranger has no
  business with the plan). Not atomic: two identities made at once may pass it by one.
- Shown on the Portal page of a portal object when there's a limit (a warning once reached).
  Not in the console's workspace page (it counts across workspaces), nor in `workspace:plan`.
- Docs: workspaces.md (Plans), portal.md. Tests: `PortalUserLimitTest`, `PortalSignupTest`,
  `ConfiguredPlansTest`.
- **Phase 5 is done**: CORS, the look, the recipes, the plans.

## After the plan

### A portal's application kept to some portal roles (branch `portal_app_roles`, 2026-12-23)

Asked by the user once the phases were done: every person of a portal could allow its
applications; now an application may be kept to some of its portal roles.

- `core.oauth_client.portal_roles` (JSONB, `[]` for everyone; `Version20261230100000`),
  `OAuthClient::$portalRoles` and `admitsRoles()`. Checked in `OAuthMembers::allowed()`, so at
  the consent, every refresh and every request: losing the last role stops the tokens at once.
- Set when registering (**Only for the portal roles**), changed on the application's row (**Who
  may use it**, `admin_api_app_roles`), both needing `admin.portal`. `OAuthApps::keepToRoles()`
  refuses a members' application and a role that isn't a portal one.
- A role renamed is followed (`RoleRenamed`, `renamePortalRole()`); a role deleted is kept in the
  list and matches no one (the row warns): dropping it could leave the list empty, which means
  everyone.
- Docs: api.md, "Portal applications". Tests in `PortalOAuthTest`.
- **Security review fix** (branch `fix_portal_app_roles_review`, 2026-12-23): saving the row's
  form dropped a deleted role (the form can't show it), and with it alone the list became empty,
  which is everyone; now the deleted roles stay whatever is saved, and opening the application to
  everyone is a checkbox of its own (no role ticked without it is refused). The boxes were keyed
  by the roles' descriptions, which may repeat: now by name, the description as the label. The
  workspace's own application's roles are a super admin's to change, as registering it.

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
