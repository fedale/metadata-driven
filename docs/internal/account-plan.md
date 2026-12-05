# Plan: a profile photo, two-factor authentication, deleting your account

Status: **done** on 2026-11-28; approved the same day: the user took the eight recommended options ("Decided" below),
and wants 2FA turned on and off from the account page. Phase 0 (the photo) done on branch
`account_photo` on 2026-11-28: `AccountPhotos` (User Application, `Photo/`) and
`FlysystemAccountPhotos` (Imagine, autorotated, `THUMBNAIL_OUTBOUND`) on a storage of its own,
`account_photos` (`ACCOUNT_PHOTOS_DIR`), not the File module's (whose thumbnails and GC are the
workspaces'); the version on `core.app_user_profile.photo` (migration `Version20261128180000`),
carried by `SecurityUser` for the top bar; `account/_avatar.html.twig` for the photo or the
initials. Merged into `main` on 2026-11-28.

Phase 1 (2FA) done on branch `account_2fa` on 2026-11-28: `scheb/2fa-bundle` 8.9 with its TOTP,
backup-code and trusted-device packages, `endroid/qr-code` for the QR code (SVG); `TwoFactorManager`
and `TotpKeyBox` (User Application, `TwoFactor/`), the key in `core.app_user.totp_secret`, the backup
codes in `core.user_backup_code` (migration `Version20261128200000`); `TwoFactorController` on the
account page, `security/2fa_form.html.twig` for the sign-in, the `otp-input` and `clipboard`
Stimulus controllers. Found on the way: the session's registration, the last sign-in and the
activity wait for the second factor (`TwoFactorTokenInterface`); `SecurityUser` keeps its TOTP key
out of the session (`__serialize()`); a backup code is used as it is checked (one statement); the
trusted devices' cookie is signed with `SECURITY_TOTP_KEY` (the tests' `APP_SECRET` is shorter than
the 256 bits it needs); the codes are throttled (`two_factor_code`, reset by a right code). The
trusted devices are not listed with the sessions as the plan said: their cookie is signed, not
stored, so there is nothing to list; **Forget the trusted devices** forgets them all. Merged into
`main` on 2026-11-28. A security review's findings then fixed on branch `two_factor_hardening`:
turning 2FA on asks for the password (as turning it off does), and signs the account's other
sessions out with their cookies (one signed in with a stolen password would otherwise go on).
Merged into `main` on 2026-11-28.

Phase 2 (deleting the account) done on branch `account_delete`, in the worktree
`../metadata-driven-account-delete` (the account menu was being built in the main checkout), on
2026-11-28: `AccountDeletion` (User Application, `Deletion/`) and two events of the User Contract,
`AccountDeletionRequested` (a module refuses: `AccountDeletionGuard` in Admin Application, the only
super admin of a workspace) and `AccountDeleting` (each module deletes what it keeps: the RBAC
assignments in every workspace, Admin; the notifications, Notification's `ForgetDeletedAccount`);
the danger zone and its dialog (`account-delete` Stimulus controller), `/account/delete` without
JavaScript, the email `account_deleted`, `user:delete --force`. Found on the way: switching
workspaces clears the entity manager, so the account is loaded again before it is removed. No page
shows a record's `created_by` yet, so there is no "Deleted user" to show. Merged into `main` on
2026-11-28: the plan is complete.

Three additions to the account page (`/account`), asked by the user on 2026-11-28:

1. **A profile photo**, uploaded from the page.
2. **Two-factor authentication** (2FA), which each user turns on for their account.
3. **Deleting your account**, in a "Danger zone" at the bottom of the page: **Delete account**
   opens a dialog ("This action cannot be undone…"), confirmed by typing the account's email; the
   **Delete account** button of the dialog stays disabled until it matches (the user's mock-ups).

Three phases, each on its own branch, in that order: the photo is the simplest and touches nothing
else; 2FA changes the sign-in, which deleting the account then has to take into account (its codes,
its trusted devices).

## What is there already

- Accounts are global (`core.app_user`, `core.user_profile`), with memberships per workspace; the
  RBAC assignments are keyed by email in each workspace's schema.
- The File module stores files with Flysystem (`record_files`), by workspace, and makes thumbnails
  (`ThumbnailerInterface`).
- The sign-in: `form_login`, the confirmation of one session per account
  (`SessionTakeoverAuthenticator`), "keep me signed in", the sessions' registry
  (`RegisterSessionOnLogin` on `LoginSuccessEvent`).
- Records keep their creator's id (`created_by`, a UUID, no foreign key: the records are in the
  workspaces' schemas); workflows, imports and invitations keep an email (`created_by`,
  `invited_by`).

## Phase 0: the profile photo

- **Upload** on the account page: JPEG, PNG or WebP, 5 MB at most (decision 1), cropped to a square
  and resized to 256×256 (and 64×64 for the top bar) by the File module's thumbnailer; the original
  is not kept. **Remove** goes back to the initials.
- **Shown** in the top bar next to the name, on the members page, and on the account page; without
  a photo, the initials on a colour of the theme.
- **Stored** apart from the workspaces' files (the account is global): a directory of its own in the
  storage (`avatars/<user id>/<hash>.webp`), its path on `core.user_profile`; served by
  `GET /account/photo/{user}/{hash}`, to a signed-in user only, cached for a long time (the hash
  changes with the photo).
- Docs: access.md ("My account"), the tests (an upload, a file too big or of another kind, the
  removal).

## Phase 1: two-factor authentication

Symfony has no 2FA of its own; `scheb/2fa-bundle` is the de facto bundle (Symfony 7.4 and 8.x,
PHP 8.4), with its packages for TOTP (`scheb/2fa-totp`), backup codes (`scheb/2fa-backup-code`)
and trusted devices (`scheb/2fa-trusted-device`), installed with Composer and their Flex recipes.

- **Turning it on** (account page, "Two-factor authentication", a button that starts it): a QR code
  for an authenticator app (Google Authenticator, 1Password, Aegis…) and its key in text, then a
  first code to confirm, which turns it on; then **10 backup codes**, shown once (download or
  copy), each usable once. The layout the user pointed to (Twenty CRM, 2026-11-28): a short
  paragraph on authenticator apps, the QR code in a card, "Can't scan? Copy the setup key" under
  it, then "Verify the code from the app" with six one-digit boxes, `xxx-xxx`, a paste filling
  them all.
- **Signing in** with 2FA on: the password, then a page asking for the code (or a backup code). The
  sign-in is complete, and its session registered, only once the code is right. Throttled like the
  password.
- **Turning it off**, or new backup codes: asking the current password again.
- **Lost phone**: a backup code; or `user:2fa:disable <email>`, from the command line, for a system
  admin to switch it off for someone.
- **The TOTP key** is encrypted in the database (decision 4), never shown again after turning it on.
- Together with what is there: the dialog of one session per account comes after the password and
  before the code (it reveals nothing more than the password does); a "keep me signed in" cookie
  skips the code (it was given once, at the sign-in that made it); the sessions' registry and
  `RegisterSessionOnLogin` wait for the second factor (the bundle's own events), which needs care:
  today they run on the first one.
- Docs: access.md (a section "Two-factor authentication"), console.md (`user:2fa:disable`), the
  tests (turning on, a sign-in with a code, a wrong code, a backup code used twice, turning off).

## Phase 2: deleting your account

- **Danger zone** at the bottom of the account page, **Delete account** opening the dialog of the
  mock-up: typing the email enables the button (a Stimulus controller; without JavaScript, the same
  form on a page of its own, checked by the server). Decision 6: the password too.
- **What goes**, at once and for good: the account, its profile and photo, its memberships, its RBAC
  assignments in every workspace, its sessions and "keep me signed in" tokens, its 2FA, its
  notifications, its personal API tokens (added later, Api's `ForgetDeletedAccountTokens`, which
  also revokes the workspace keys it made), its password resets and pending invitations to its
  email. The session that deleted it is signed out, on the login page with a message.
- **What stays**: the records it created keep their `created_by` (shown as "Deleted user"); the
  workflows, imports and invitations it made keep its email as text (they are the workspace's
  history, decision 7).
- **Refused** while the account is the only super admin of a workspace, or the only system admin:
  the dialog says which, and to hand the role over first.
- **A confirmation email** to the address, in the account's language: "Your account was deleted".
- Also from the command line: `user:delete <email>`, for a system admin (the same refusals; `--force`
  for the last admin of a workspace being deleted anyway is not offered).
- Docs: access.md, console.md, the tests (deleting, the refusals, the records left, the email).

## Decided (the user, 2026-11-28, as recommended)

1. **The photo's size limit**: **(Recommended)** 5 MB, any of JPEG, PNG, WebP, kept as a 256×256
   WebP; or another limit.
2. **Where the photo shows**: **(Recommended)** the top bar, the members page, the account page; or
   also next to the records' creator in the grids (more work: the grids would read the profiles).
3. **2FA's methods**: **(Recommended)** an authenticator app (TOTP) with backup codes; or also a
   code by email (`scheb/2fa-email`: easier for users, weaker, and it needs the worker for the
   emails).
4. **The TOTP keys at rest**: **(Recommended)** encrypted with a key of their own,
   `SECURITY_TOTP_KEY` (sodium, as the workflows' secrets with `WORKFLOW_SECRETS_KEY`); or in
   clear in the database, as the bundle stores them by default.
5. **Trusted devices** ("Don't ask again on this device for 30 days"): **(Recommended)** yes, listed
   with the sessions, and forgotten when the password changes or from the account page; or no, a
   code at every sign-in.
6. **Confirming the deletion**: the email typed, as in the mock-up; **(Recommended)** also the
   current password (a session left open on a shared computer would otherwise be enough to delete
   the account).
7. **What a deleted account leaves**: **(Recommended)** as above, the records' creator shown as
   "Deleted user"; or the account anonymised instead of deleted (a row kept, its email and name
   replaced), which keeps the history readable but is not a deletion for the GDPR.
8. **Making 2FA required** (for the system admins, or by a workspace for its members): **(Recommended)**
   not now, optional for everyone; a later step once it is in use.
