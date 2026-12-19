# Creating accounts from the web

Asked 2026-12-19. Today an account is born in two ways only: `user:create` on the command line
(password given at once), or an invitation accepted by its recipient (`/admin/members/invite`,
or the console's "invite another admin"), who picks the password. This plan adds a third: an
admin creates the account from the web, ready to use, with its roles.

## Decisions taken with the user

- **Who creates**: a system admin from the console, for any workspace (or none); a workspace's
  admin from `/admin/members`, **only for their own workspace**.
- **Password**: both ways, chosen by the admin on each account:
  - **a link**: the account is created with an unusable random password (see "The account":
    `password_hash` stays `NOT NULL`) and gets a "set your password" email;
  - **typed by the admin**, with a **Generate** button (JavaScript, `crypto.getRandomValues()`)
    and a copy button; the account must then **change it at its first sign-in**.
- **Roles**: given at creation, in the same form.
- The plan lives here; status.md points to it.

## What stays as it is

- Accounts are global, memberships per workspace, roles per workspace keyed by the email
  (docs/access.md, "Users and workspaces"). A created account is a member of the workspaces
  chosen, nothing else.
- Invitations stay: they are the only way to add **an existing account** from a workspace (see
  "The workspace admin and existing emails").

## Design

### The account

- `core.app_user.password_hash` **stays `NOT NULL`** (the user's choice, 2026-12-19): a new
  account always has a password, never its own yet.
  - **Link mode**: an *unusable* password, 32 random bytes (`random_bytes()`) hashed with the
    accounts' hasher and thrown away at once, never shown, logged nor stored in clear. Nobody
    knows it, so nobody signs in with it, and no code path has to deal with a missing hash
    (the remember-me signature, `PasswordUpgraderInterface`, the 2FA checks of the password).
  - **Typed mode**: the hash of the password the admin typed or generated.
  - A temporary password sent to the person was ruled out: it would travel in clear (email, the
    admin's screen) and sign in until changed, which neither mode allows.
- `core.app_user.password_change_required` (`BOOLEAN NOT NULL DEFAULT false`): **true for every
  account an admin creates**, in both modes; cleared when the person chooses their own password,
  from the welcome link, a reset or the change page. In link mode the person never meets the
  forced change: the link's page sets the password and clears the flag in one go.
- Signing in with the unusable password is impossible in practice; "Forgot your password?" works
  for such an account as for anyone, and is how a lost welcome link is replaced.
- `UserManagerInterface::createAccount(NewAccount $account): CreatedAccount`, next to
  `createUser()` (kept for the console command and the tests): a `NewAccount` DTO (email, first
  and last name, `?string $password`, workspaces) and a result carrying the id and, in link mode,
  the token of the welcome link (shown once, never stored, as invitations do). Joining the
  workspaces and the roles go in the same transaction (`TransactionRunner`).
- Roles are not the User module's: the caller (Admin UI) assigns them through the RBAC services,
  inside the target workspace (`sessions->within($workspace, …)` on the console, as
  `toggleAdmin()` does). The assignments are keyed by the canonical email.

### The welcome link

- Reuses `core.app_user_password_reset`, with a `kind` column (`reset` | `welcome`): a welcome
  link lasts 7 days (a reset an hour), and its page says "Choose your password" instead of
  "Reset your password". Same rules otherwise: one pending per account, used once, refused for
  a deactivated account. Resending replaces the pending one.
- The email (`WelcomeMailInterface`, User Contract, implemented by `User\Application\WelcomeMail`:
  the command line and the Admin UI both send it, and Admin sees only the User Contract): from the
  workspace's host (or its domain once verified; the console's for an account of no workspace),
  in the creator's language; the link is also shown once in the page,
  for an address that receives no mail (as invitations do). `MailNotSent` is a flash, not a
  failure: the account exists.

### The forced change

- A listener on the requests (`kernel.request`, after the firewall) sends a signed-in account
  with `password_change_required` to `/account/password/change`; only that page, the sign-out and
  the assets pass. It skips a `TwoFactorTokenInterface` (status.md, "Two-factor authentication")
  and the API's stateless firewalls (a token cannot be made before the change anyway: its page
  is behind the redirect).
- The page asks the current password (the one the admin gave) and the new one twice, through
  `changePassword()`, which clears the flag; the other sessions end as on any change.
- `SecurityUser` carries the flag, reloaded by `UserProvider::refreshUser()`, so the redirect
  stops on the next request after the change.

### The password generator

- A Stimulus controller of the app (`assets/controllers/password_generator_controller.js`):
  20 characters from an alphabet without look-alikes (`0/O`, `1/l/I`), `crypto.getRandomValues()`
  with rejection sampling (no modulo bias), shows the value (the field turns from `password` to
  `text`), copy button. The server checks the minimum length as for any password
  (`MIN_PASSWORD_LENGTH`); nothing generated is trusted more than a typed password.

### The console (system admin)

- **`/console/accounts`**, a new entry of the console's menu: every account of the installation
  (email, name, active, system admin, workspaces, last sign-in), search, paged (gridview).
- **Create account** there: email, names, password mode, and any number of workspaces, each with
  its roles (the workspace's roles, read within it; the super admin role among them). No
  workspace is allowed (an account to add later).
- The workspace's console page gets **Create account** next to "invite another admin", with that
  workspace preselected.
- An email that has an account already: the console says so (the system admin sees every
  account) and offers to add it to the workspaces instead (`workspace:member:add`'s service).
- Every creation, resent link and refusal goes to the system admins' log (`account.created`,
  `account.welcome_link_sent`), without the password.

### The workspace admin

- **`/admin/members/create`**, a third tab next to Members / Invitations / Invite (and **Add
  member** offers both), for whoever passes `canManageMembers()`: email, names, password mode,
  roles among those they may grant (`canGrant()`, as the roles form of a member). The new account
  joins the current workspace only; no way to name another.
- Limited with the invitations' rate (20 an hour per admin, the same limiter).

#### The workspace admin and existing emails

Accounts are global, so "this email is taken" would tell a workspace admin that the address has
an account somewhere in the installation, which invitations were built never to tell
(tenant-admin-ui-plan.md, part A2). And a workspace admin must never set the password of an
account that exists. So, when the email has an account already:

- nothing of the account changes (no password, no flag);
- an **invitation** is sent instead, with the roles chosen (assignments ahead of the acceptance,
  as the console's admin invitations do, and `keepAssignments` as `add()` weighs it today);
- the page answers with the same sentence in both cases ("Done: the account is ready, or, if the
  address already had one, it got an invitation to join"), and goes to the members page.

The admin who typed a password may then hand out a password that does not work: that's the price
of not revealing the account, said in the form's help text.

### Command line

- `user:create` gets `--send-link` (no password asked, the welcome link sent and printed) and
  `--must-change` (with a password given). Without either it keeps making an account whose
  password is its own (the first administrator's). No `--role`: the User module doesn't see
  Access (deptrac), and `rbac:assign` does it; the command says so.

### Reaching the console from a workspace

Today the console is reached only by typing `https://console.<base host>` (`console.localhost` in
development): no page of a workspace links to it. The account menu of the top bar gets
**System console** for system admins, an absolute URL to the console host (the console's own
sign-in, a session of its own, as now).

## Phases

Each on its own branch, reviewed before the next.

0. **The console link** in the account menu, for system admins. Small, independent.
1. **The account and the CLI**: migration (`password_change_required`, `kind` on the resets),
   the unusable password of link mode, `createAccount()`, the welcome link and its page, the
   forced change (listener, page), `user:create` flags. Tests: link mode end to end (mail, page, sign-in), typed mode
   (sign-in, redirect, change, flag cleared), an account in link mode cannot sign in before the
   link and gets no forced change after it.
2. **The console**: `/console/accounts` (list, create, resend link), the workspace page's
   button, roles per workspace, the log, the password generator. Tests as a system admin.
3. **The workspace admin**: `/admin/members/create`, grantable roles only, the existing-email
   path (an invitation, the same answer), the rate limit. Tests: a role the admin doesn't hold
   is refused, an existing email gets an invitation and keeps its password, another workspace
   can't be named.
4. **A workflow event** (optional): `UserCreated` (User Contract), offered to the system admins'
   workflows next to "a member added".

Docs with each phase: access.md (users, the members page, `user:create`), workspaces.md (the
console, Users), admin.md, console.md, the `messages.*.yaml` and `errors.*.yaml` of every
language, status.md.

## Phase 1, as delivered (2026-12-19, branch `account_creation`)

- Migration `Version20261219120000`: `core.app_user.password_change_required`,
  `core.app_user_password_reset.kind` (`PasswordLinkKind`: `reset`, an hour; `welcome`, a week).
- `User::choosePassword()` (a change, a reset, the welcome link: clears the flag) next to
  `changePasswordHash()` (the rehash on sign-in: leaves it). `UserManagerInterface::createAccount()`
  and `openPasswordLink()` (the reset's page tells the two kinds apart); `openPasswordReset()` stays.
- The forced change: `RequirePasswordChange` (request listener, priority 4) and
  `/account/password/change` (AccountController, answering on the console too); the UI reads the
  flag through `Application\PasswordChangeRequirement`, which `SecurityUser` implements.
- `user:create --send-link | --must-change`; no `--role` (see "Command line").
- Tests: `AccountCreationTest`.

## Phase 2, as delivered (2026-12-19, branch `console_accounts`)

- `ConsoleAccountController` (Admin UI): `/console/accounts` (list), `/console/accounts/new`
  (`?workspace=<slug>` ticks one), `POST /console/accounts/welcome` (the link sent again, the
  account's email in a CSRF-protected form). **Accounts** in the console's menu, **Create
  account** on a workspace's page.
- The list is a table with a search (`?q=`, email or name, LIKE's wildcards escaped) and pages of
  50, not the gridview: a grid source must implement the bundle's interface, which the User
  Contract may not extend (it sees only Shared), and Admin may not read core.app_user itself.
  `UserManagerInterface::accounts()` (`Account`, `AccountList`) and `requestWelcomeLink()`.
- The form: one group per workspace (its box, its roles read in its session); roles of a
  workspace left unticked are ignored. A taken address: the error, logged as refused, and the
  **Add it to the workspaces ticked** button (`addToWorkspace()`, roles added to those held,
  `member.added` per workspace); nothing of the account changes.
- Log: `account.created` (details: `password` `welcome_link` | `given`, the workspaces and their
  roles; refused with the reason), `account.welcome_link_sent`, `account.welcome_email` (failed),
  `member.added`.
- The generator: `password_generator_controller.js` (Generate, Show, Copy).
- Tests: `ConsoleAccountTest`.

## Phase 3, as delivered (2026-12-19, branch `member_creation`)

- `AdminMemberController::create()`, `/admin/members/create` (`admin_member_create`), a fourth
  child of **Members** in the sidebar and a **Create account** button on the members list. The
  form (`create_member`): email, names, the mode, the password with the generator, roles among
  `grantable()` (a forged one: 422). The workspace is the current one, never named.
- **Said clearly** (decided with the user, in place of "the same answer"): an address that has an
  account gets an invitation, and the flash says so (`admin.members.create_existing`); the page
  goes to **Invitations**. Hiding it bought little: the account appears among the members or not.
- **The roles ride on the invitation** (decided with the user: effective on acceptance, nothing
  left if revoked), in place of assignments made ahead: migration `Version20261219140000`,
  `core.workspace_invitation.roles` (JSONB), `Invitation::$roles`, `UserManager::invite(...,
  roles:)`. `InvitationController` gives them on acceptance: added to the assignments kept when
  the inviter outranked the address, alone after `revokeAll()` otherwise. The **Invitations**
  list shows them.
- A new account: the assignments keyed by the address before it existed (a console invitation
  revoked, say) are revoked when the admin doesn't hold them all, as an invitation of theirs
  would on acceptance; then the roles ticked.
- The rate: the invitations' limiter (`invitationMail->allow()`), 20 an hour, either way.
- Tests: `MemberAccountCreationTest`.

## Phase 4, as delivered (2026-12-19, branch `user_created_event`)

- **Once per account** (decided with the user), in no workspace: `UserCreated` (User Contract
  event: email, names, the workspaces joined, how the password comes: `own`, `welcome_link`,
  `to_change`), raised by `UserManager::createUser()` (the invitations, the first administrator,
  `user:create` without flags) and `createAccount()`, before the memberships and their
  `MemberAdded`.
- `TriggerEvent::UserCreated` (`user_created`), a platform event of no workspace
  (`isOutsideWorkspaces()`): `PlatformWorkflows` keeps it with no workspace id and names the
  workspaces in `$trigger.workspaces` when it runs; `WorkflowEngine::runPlatform()` takes a null
  workspace (no `$user`, no `$workspace`).
- Steps: `if`, `filter`, `refuse`, `http_request` only (`StepType::forAccount()`, checked by
  `DefinitionParser`, `workflow.definition.account_step`): `send_email` reaches a workspace's
  members, `install_package` and `assign_role` act in one; `member_added` does those.
- No "created by" in `$trigger`: the User module does not know who is signed in; the system
  admins' log has it.
- Tests: `PlatformWorkflowsTest` (the run, the trigger's data, the steps refused),
  `DefinitionParserTest`.

## Open questions

- Whether a workspace admin may also **resend** the welcome link of an account they created
  (that would tell them the account never signed in): proposed no, they resend nothing; the
  person uses "Forgot your password?".
- Whether the welcome link should also turn on two-factor authentication on first sign-in when a
  workspace requires it: there is no such requirement yet, so not in this plan.
