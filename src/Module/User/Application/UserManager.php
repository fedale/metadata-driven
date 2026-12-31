<?php

declare(strict_types=1);

namespace App\Module\User\Application;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferencesInterface;
use App\Module\User\Application\Photo\AccountPhotos;
use App\Module\User\Application\Session\RememberMeTokens;
use App\Module\User\Application\Session\UserSessions;
use App\Module\User\Contract\Dto\Account;
use App\Module\User\Contract\Dto\AccountList;
use App\Module\User\Contract\Dto\ChangedEmail;
use App\Module\User\Contract\Dto\CreatedAccount;
use App\Module\User\Contract\Dto\EmailChange;
use App\Module\User\Contract\Dto\Invitation;
use App\Module\User\Contract\Dto\Member;
use App\Module\User\Contract\Dto\NewAccount;
use App\Module\User\Contract\Dto\PasswordLink;
use App\Module\User\Contract\Dto\PasswordReset;
use App\Module\User\Contract\Dto\Profile;
use App\Module\User\Contract\Event\AccountEmailChanged;
use App\Module\User\Contract\Event\AccountPasswordChanged;
use App\Module\User\Contract\Event\MemberAdded;
use App\Module\User\Contract\Event\UserCreated;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Domain\Exception\InvalidUser;
use App\Module\User\Domain\Model\PasswordLinkKind;
use App\Module\User\Domain\Model\User;
use App\Module\User\Domain\Model\UserProfile;
use App\Module\User\Domain\Repository\EmailChangeRepository;
use App\Module\User\Domain\Repository\InvitationRepository;
use App\Module\User\Domain\Repository\MembershipRepository;
use App\Module\User\Domain\Repository\PasskeyRepository;
use App\Module\User\Domain\Repository\PasswordResetRepository;
use App\Module\User\Domain\Repository\UserRepository;
use App\Shared\Transaction\TransactionRunner;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class UserManager implements UserManagerInterface
{
    public const int MIN_PASSWORD_LENGTH = 12;

    /** How long an invitation lasts. */
    private const string INVITATION_LIFETIME = '+7 days';
    /** A day: the person asked now, and reads the new mailbox soon. */
    private const string EMAIL_CHANGE_LIFETIME = '+1 day';

    /** Wrong passwords that burn an invitation: guessing, or probing for an account, is costly. */
    public const int INVITATION_MAX_FAILURES = 5;

    /** How long a password reset's link works. */

    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        private readonly UserRepository $users,
        private readonly MembershipRepository $memberships,
        private readonly InvitationRepository $invitations,
        private readonly CurrentWorkspace $workspace,
        private readonly PasswordHasherFactoryInterface $hashers,
        // config/packages/rate_limiter.yaml
        private readonly RateLimiterFactoryInterface $invitationPasswordLimiter,
        private readonly RateLimiterFactoryInterface $passwordChangeLimiter,
        #[Autowire('%kernel.enabled_locales%')]
        private readonly array $enabledLocales,
        private readonly EventDispatcherInterface $events,
        private readonly PasswordResetRepository $passwordResets,
        private readonly UserSessions $sessions,
        private readonly AccountPhotos $photos,
        private readonly RememberMeTokens $rememberMeTokens,
        private readonly PreferencesInterface $preferences,
        private readonly TransactionRunner $transactions,
        private readonly EmailChangeRepository $emailChanges,
        private readonly PasskeyRepository $passkeys,
    ) {
    }

    /**
     * Makes the user a member, and says so when they were not one already.
     */
    private function join(string $workspaceId, User $user): bool
    {
        $added = $this->memberships->add($workspaceId, $user->getId());
        if ($added) {
            $this->events->dispatch(new MemberAdded($user->getEmail(), $workspaceId));
        }

        return $added;
    }

    public function createUser(string $email, string $plainPassword, ?string $firstName = null, ?string $lastName = null): string
    {
        $email = User::normalizeEmail($email);
        if (null !== $this->users->findByEmail($email)) {
            throw InvalidUser::emailTaken($email);
        }
        if (mb_strlen($plainPassword) < self::MIN_PASSWORD_LENGTH) {
            throw InvalidUser::passwordTooShort(self::MIN_PASSWORD_LENGTH);
        }

        // The hasher configured for every password user (security.yaml), not one per class.
        $hash = $this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class)->hash($plainPassword);
        $user = new User(Uuid::v7(), $email, $hash);
        new UserProfile(Uuid::v7(), $user, $firstName, $lastName);
        $this->users->save($user);
        $workspaceIds = $this->workspace->isSelected() ? [$this->workspace->id()] : [];
        // Before its memberships: the account comes first, then where it joins.
        $this->events->dispatch(new UserCreated($user->getEmail(), $firstName, $lastName, $workspaceIds, UserCreated::PASSWORD_OWN));
        foreach ($workspaceIds as $workspaceId) {
            $this->join($workspaceId, $user);
        }

        return $user->getId()->toRfc4122();
    }

    public function createAccount(NewAccount $account): CreatedAccount
    {
        $email = User::normalizeEmail($account->email);
        if (null !== $this->users->findByEmail($email)) {
            throw InvalidUser::emailTaken($email);
        }
        if (null !== $account->password && mb_strlen($account->password) < self::MIN_PASSWORD_LENGTH) {
            throw InvalidUser::passwordTooShort(self::MIN_PASSWORD_LENGTH);
        }
        $hasher = $this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class);
        // No password given: an unusable one, random and thrown away at once, so that the column
        // is never empty and nobody knows it; the welcome link chooses the real one.
        $hash = $hasher->hash($account->password ?? bin2hex(random_bytes(32)));

        return $this->transactions->run(function () use ($account, $email, $hash): CreatedAccount {
            $user = new User(Uuid::v7(), $email, $hash);
            $user->requirePasswordChange();
            new UserProfile(Uuid::v7(), $user, $account->firstName, $account->lastName);
            $this->users->save($user);
            $workspaceIds = array_values(array_unique($account->workspaceIds));
            $this->events->dispatch(new UserCreated($user->getEmail(), $account->firstName, $account->lastName, $workspaceIds, $account->sendsLink() ? UserCreated::PASSWORD_WELCOME_LINK : UserCreated::PASSWORD_TO_CHANGE));
            foreach ($workspaceIds as $workspaceId) {
                $this->join($workspaceId, $user);
            }
            $link = $account->sendsLink() ? $this->newPasswordLink($user, PasswordLinkKind::Welcome) : null;

            return new CreatedAccount($user->getId()->toRfc4122(), $user->getEmail(), $link);
        });
    }

    public function accounts(string $search = '', int $offset = 0, int $limit = 50): AccountList
    {
        $accounts = [];
        foreach ($this->users->search($search, max(0, $offset), max(1, $limit)) as $user) {
            $accounts[] = new Account(
                $user->getId()->toRfc4122(),
                $user->getEmail(),
                $user->getDisplayName(),
                $user->isActive(),
                $user->isSystemAdmin(),
                $user->isPasswordChangeRequired(),
                $user->getCreatedAt(),
                $user->getLastLoginAt(),
                $this->memberships->workspacesOf($user->getId()),
            );
        }

        return new AccountList($accounts, $this->users->countMatching($search));
    }

    public function requestWelcomeLink(string $email): ?PasswordReset
    {
        $user = $this->users->findByEmail(User::normalizeEmail($email));
        if (null === $user || !$user->isActive() || !$user->isPasswordChangeRequired()) {
            return null;
        }

        return $this->newPasswordLink($user, PasswordLinkKind::Welcome);
    }

    public function changeLocale(string $email, ?string $locale): void
    {
        if (null !== $locale && Profile::AUTO_LOCALE !== $locale && !\in_array($locale, $this->enabledLocales, true)) {
            throw InvalidUser::unknownLocale($locale, $this->enabledLocales);
        }
        $user = $this->users->findByEmail($email) ?? throw InvalidUser::notFound($email);
        $profile = $user->getProfile() ?? new UserProfile(Uuid::v7(), $user);
        $profile->changeLocale($locale);
        $this->users->save($user);
    }

    public function changeTheme(string $email, ?string $theme): void
    {
        if (null !== $theme && !\in_array($theme, Profile::THEMES, true)) {
            throw InvalidUser::unknownTheme($theme, Profile::THEMES);
        }
        $user = $this->users->findByEmail($email) ?? throw InvalidUser::notFound($email);
        $profile = $user->getProfile() ?? new UserProfile(Uuid::v7(), $user);
        $profile->changeTheme($theme);
        $this->users->save($user);
    }

    public function changeFormats(string $email, array $formats): void
    {
        foreach ($formats as $format => $value) {
            $preference = \in_array($format, Profile::FORMATS, true) ? Preference::from($format) : throw InvalidUser::unknownFormat($format, (string) $value);
            if (null !== $value && PreferencesInterface::AUTO !== $value && !\in_array($value, $this->preferences->values($preference), true)) {
                throw InvalidUser::unknownFormat($format, $value);
            }
        }
        $user = $this->user($email);
        ($user->getProfile() ?? new UserProfile(Uuid::v7(), $user))->changeFormats($formats);
        $this->users->save($user);
    }

    public function chooseNotificationsByEmail(string $email, bool $byEmail): void
    {
        $user = $this->user($email);
        $profile = $user->getProfile() ?? new UserProfile(Uuid::v7(), $user);
        $profile->chooseNotificationsByEmail($byEmail);
        $this->users->save($user);
    }

    public function addToWorkspace(string $email, string $workspaceId): bool
    {
        return $this->join($workspaceId, $this->user($email));
    }

    public function removeFromWorkspace(string $email, string $workspaceId): bool
    {
        $user = $this->user($email);
        $removed = $this->memberships->remove($workspaceId, $user->getId());
        // Their sessions there end at their next request anyway (UserProvider): out of their list now.
        $this->sessions->revokeInWorkspace($user->getId()->toRfc4122(), $workspaceId);

        return $removed;
    }

    public function isActiveMember(string $email, string $workspaceId): bool
    {
        $user = $this->users->findByEmail(User::normalizeEmail($email));

        return null !== $user && $user->isActive() && $this->memberships->isMember($workspaceId, $user->getId());
    }

    public function membersOf(string $workspaceId): array
    {
        return $this->memberships->membersOf($workspaceId);
    }

    public function members(string $workspaceId): array
    {
        return array_map(static function (array $row): Member {
            $name = trim(($row['first_name'] ?? '').' '.($row['last_name'] ?? ''));

            return new Member(
                $row['email'],
                '' !== $name ? $name : $row['email'],
                null === $row['last_login_at'] ? null : new \DateTimeImmutable($row['last_login_at']),
                self::mailLocale($row['locale']),
                true === $row['notify_by_email'],
                $row['is_active'],
                $row['id'],
                $row['photo'],
            );
        }, $this->memberships->membersWithProfiles($workspaceId));
    }

    public function profile(string $email): Profile
    {
        $user = $this->user($email);

        return new Profile($user->getEmail(), $user->getProfile()?->getFirstName(), $user->getProfile()?->getLastName(), $user->getProfile()?->notifiesByEmail() ?? false, $user->getTheme(), $user->getId()->toRfc4122(), $user->getPhoto(), $user->getLocale(), $user->getFormats(), null !== $user->getEmailVerifiedAt());
    }

    public function changePhoto(string $email, string $path): void
    {
        $user = $this->user($email);
        $userId = $user->getId()->toRfc4122();
        $before = $user->getPhoto();
        $version = $this->photos->store($userId, $path);
        ($user->getProfile() ?? new UserProfile(Uuid::v7(), $user))->changePhoto($version);
        $this->users->save($user);
        if (null !== $before) {
            $this->photos->delete($userId, $before);
        }
    }

    public function removePhoto(string $email): void
    {
        $user = $this->user($email);
        $before = $user->getPhoto();
        if (null === $before) {
            return;
        }
        $user->getProfile()?->changePhoto(null);
        $this->users->save($user);
        $this->photos->delete($user->getId()->toRfc4122(), $before);
    }

    public function rename(string $email, ?string $firstName, ?string $lastName): void
    {
        $user = $this->user($email);
        ($user->getProfile() ?? new UserProfile(Uuid::v7(), $user))->rename($firstName, $lastName);
        $this->users->save($user);
    }

    public function changePassword(string $email, string $currentPassword, string $newPassword): void
    {
        $user = $this->user($email);
        // The try taken before the check: concurrent requests can't make more.
        if (!$this->passwordChangeLimiter->create($user->getEmail())->consume()->isAccepted()) {
            throw InvalidUser::tooManyTries();
        }
        $hasher = $this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class);
        if (!$hasher->verify($user->getPasswordHash(), $currentPassword)) {
            throw InvalidUser::wrongPassword();
        }
        if (mb_strlen($newPassword) < self::MIN_PASSWORD_LENGTH) {
            throw InvalidUser::passwordTooShort(self::MIN_PASSWORD_LENGTH);
        }
        $user->choosePassword($hasher->hash($newPassword));
        // A trusted device skips the code, not the password: a new password asks for both again.
        $user->forgetTrustedDevices();
        $this->users->save($user);
        // A change of email asked with the old password goes: a new password takes the account
        // back from whoever knew it.
        $this->emailChanges->cancel($user->getId());
        // Every session ends (the password hash differs, isEqualTo()), and leaves the list; the
        // one that changed it is signed in again by its controller, a session of its own.
        $this->sessions->revokeAll($user->getId()->toRfc4122());
        $this->events->dispatch(new AccountPasswordChanged($user->getEmail(), $user->getId()->toRfc4122()));
    }

    public function requestPasswordReset(string $email): ?PasswordReset
    {
        $user = $this->users->findByEmail(User::normalizeEmail($email));
        if (null === $user || !$user->isActive()) {
            return null;
        }

        return $this->newPasswordLink($user, PasswordLinkKind::Reset);
    }

    public function openPasswordReset(string $token): ?string
    {
        return $this->openPasswordLink($token)?->email;
    }

    public function openPasswordLink(string $token): ?PasswordLink
    {
        $pending = $this->passwordResets->pending(hash('sha256', $token), new \DateTimeImmutable());
        $user = null === $pending ? null : $this->users->findByEmail($pending['email']);

        return null !== $pending && null !== $user && $user->isActive() ? new PasswordLink($user->getEmail(), PasswordLinkKind::Welcome === $pending['kind']) : null;
    }

    /**
     * A link to choose a password, in place of the one the account had pending: the token is in
     * the returned link only, its SHA-256 stored.
     */
    private function newPasswordLink(User $user, PasswordLinkKind $kind): PasswordReset
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = new \DateTimeImmutable();
        $expiresAt = $now->modify($kind->lifetime());
        $this->passwordResets->replace($user->getId(), hash('sha256', $token), $now, $expiresAt, $kind);

        return new PasswordReset($user->getEmail(), $token, $expiresAt, self::mailLocale($user->getLocale()), $user->getFormats());
    }

    public function resetPassword(string $token, string $newPassword): string
    {
        $link = $this->openPasswordLink($token) ?? throw InvalidUser::passwordResetNotFound();
        $email = $link->email;
        if (mb_strlen($newPassword) < self::MIN_PASSWORD_LENGTH) {
            throw InvalidUser::passwordTooShort(self::MIN_PASSWORD_LENGTH);
        }
        // Used first, then the password: of two requests with the same link, one only changes it.
        if (!$this->passwordResets->use(hash('sha256', $token), new \DateTimeImmutable())) {
            throw InvalidUser::passwordResetNotFound();
        }
        $user = $this->user($email);
        // A reset's link only went to the address: followed, it's theirs. Not the welcome link,
        // shown to the admin who made the account as well as mailed.
        if (!$link->welcome) {
            $user->verifyEmail(new \DateTimeImmutable());
        }

        return $this->takeBack($user, $newPassword);
    }

    public function replacePassword(string $email, #[\SensitiveParameter] string $newPassword, bool $mustChange = false): string
    {
        $user = $this->user($email);
        if (mb_strlen($newPassword) < self::MIN_PASSWORD_LENGTH) {
            throw InvalidUser::passwordTooShort(self::MIN_PASSWORD_LENGTH);
        }
        $this->passwordResets->cancel($user->getId());

        return $this->takeBack($user, $newPassword, $mustChange);
    }

    /**
     * A new password not given after the current one: what the old one opened ends.
     */
    private function takeBack(User $user, #[\SensitiveParameter] string $newPassword, bool $mustChange = false): string
    {
        // A new hash: every session and remember-me cookie of the account ends
        // (SecurityUser::isEqualTo(), the cookie's signature).
        $user->choosePassword($this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class)->hash($newPassword));
        if ($mustChange) {
            $user->requirePasswordChange();
        }
        $user->forgetTrustedDevices();
        $this->users->save($user);
        // A reset takes the account back from whoever held it: a passkey they added would sign them
        // in again. One changed with the current password keeps them, and its page says so.
        $this->passkeys->removeAllOf($user->getId());
        // A change of email asked with the old password goes, as for a password changed.
        $this->emailChanges->cancel($user->getId());
        $this->sessions->revokeAll($user->getId()->toRfc4122());
        $this->events->dispatch(new AccountPasswordChanged($user->getEmail(), $user->getId()->toRfc4122(), reset: true));

        return $user->getEmail();
    }

    public function setSystemAdmin(string $email, bool $systemAdmin): void
    {
        $user = $this->user($email);
        $systemAdmin ? $user->grantSystemAdmin() : $user->revokeSystemAdmin();
        $this->users->save($user);
    }

    public function systemAdmins(): array
    {
        return array_map(static fn (User $user): string => $user->getEmail(), $this->users->systemAdmins());
    }

    public function deactivate(string $email): bool
    {
        $user = $this->user($email);
        if (!$user->isActive()) {
            return false;
        }
        // The console must keep someone who can enter it: this is done from there.
        $others = array_filter($this->users->systemAdmins(), static fn (User $admin): bool => $admin->isActive() && !$admin->getId()->equals($user->getId()));
        if ($user->isSystemAdmin() && [] === $others) {
            throw InvalidUser::onlySystemAdmin();
        }
        $user->deactivate();
        $this->users->save($user);
        // Activated again, the account must not find a change of email waiting.
        $this->emailChanges->cancel($user->getId());
        // Its sessions would end at their next request anyway (UserProvider): out of the registry
        // now, with every "keep me signed in" token, the ones of no registered session too.
        $this->sessions->revokeAll($user->getId()->toRfc4122());
        $this->rememberMeTokens->deleteFor($user->getEmail());

        return true;
    }

    public function activate(string $email): bool
    {
        $user = $this->user($email);
        if ($user->isActive()) {
            return false;
        }
        $user->activate();
        $this->users->save($user);

        return true;
    }

    public function invite(string $email, string $workspaceId, string $invitedBy, bool $keepAssignments, bool $replaceOthers = false, array $roles = []): string
    {
        $email = User::normalizeEmail($email);
        // Inviting a member would only be a way to touch what they have here; their membership
        // is no secret to the workspace's admins.
        $user = $this->users->findByEmail($email);
        if (null !== $user && $this->memberships->isMember($workspaceId, $user->getId())) {
            throw InvalidUser::alreadyMember($email);
        }
        // One pending invitation per email: a new one replaces the inviter's own. Another
        // inviter's stands until revoked (in the open, on the members page): replacing it would
        // be a way to change what it carries, or to take it over.
        $pending = $this->invitations->pendingOf($workspaceId, $email, new \DateTimeImmutable(), self::INVITATION_MAX_FAILURES);
        if (null !== $pending && $pending->invitedBy !== $invitedBy && !$replaceOthers) {
            throw InvalidUser::invitedByAnother($email, $pending->invitedBy);
        }
        $this->invitations->removePendingOf($workspaceId, $email);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = new \DateTimeImmutable();
        $this->invitations->add(
            new Invitation(Uuid::v7()->toRfc4122(), $email, $invitedBy, $now, $now->modify(self::INVITATION_LIFETIME), $keepAssignments, array_values(array_unique($roles))),
            $workspaceId,
            hash('sha256', $token),
        );

        return $token;
    }

    public function invitations(string $workspaceId): array
    {
        return $this->invitations->pending($workspaceId, new \DateTimeImmutable(), self::INVITATION_MAX_FAILURES);
    }

    public function revokeInvitation(string $workspaceId, string $id): bool
    {
        return Uuid::isValid($id) && $this->invitations->remove($workspaceId, $id);
    }

    public function openInvitation(string $workspaceId, string $token): ?Invitation
    {
        return $this->invitations->findPending($workspaceId, hash('sha256', $token), new \DateTimeImmutable(), self::INVITATION_MAX_FAILURES);
    }

    public function acceptInvitation(string $workspaceId, string $token, string $password, ?string $firstName = null, ?string $lastName = null): Invitation
    {
        $invitation = $this->openInvitation($workspaceId, $token) ?? throw InvalidUser::invitationNotFound();
        $user = $this->users->findByEmail($invitation->email);
        if (null === $user) {
            $this->createUser($invitation->email, $password, $firstName, $lastName);
            $user = $this->users->findByEmail($invitation->email) ?? throw InvalidUser::notFound($invitation->email);
        } else {
            // Every try is taken before the password is checked, so concurrent requests can't
            // try more than are left: the account's (whatever the invitation: inviting again
            // gives no more guesses), then the invitation's (burned at the fifth). A right
            // password uses one too; the invitation is used up then anyway. Always checked, a
            // member's included: the next step signs the account in.
            if (!$this->invitationPasswordLimiter->create($user->getEmail())->consume()->isAccepted()) {
                throw InvalidUser::tooManyTries();
            }
            if (!$this->invitations->takeAttempt($invitation->id, self::INVITATION_MAX_FAILURES)) {
                throw InvalidUser::invitationNotFound();
            }
            // A deactivated account fails as a wrong password does, as at sign-in: nothing told.
            if (!$this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class)->verify($user->getPasswordHash(), $password) || !$user->isActive()) {
                throw InvalidUser::wrongPassword();
            }
            // A member already (added meanwhile): nothing of theirs is taken away.
            if ($this->memberships->isMember($workspaceId, $user->getId())) {
                $invitation = new Invitation($invitation->id, $invitation->email, $invitation->invitedBy, $invitation->createdAt, $invitation->expiresAt, true);
            }
        }
        // Not a verified address: the invitation's link is shown to the admin too.
        $this->join($workspaceId, $user);
        $this->invitations->markAccepted($invitation->id, new \DateTimeImmutable());

        return $invitation;
    }

    public function canonicalEmail(string $email): ?string
    {
        try {
            return $this->users->findByEmail(User::normalizeEmail($email))?->getEmail();
        } catch (InvalidUser) {
            return null;
        }
    }

    /**
     * The language of the emails to an account: the one it chose; null (the sender's choice) when
     * it inherits, or wants its browser's, which an email has not.
     */
    public function requestEmailChange(string $email, #[\SensitiveParameter] string $password, string $newEmail): ?EmailChange
    {
        $user = $this->user($email);
        // The try taken before the check, as for a new password: the same limit, the same guess.
        if (!$this->passwordChangeLimiter->create($user->getEmail())->consume()->isAccepted()) {
            throw InvalidUser::tooManyTries();
        }
        if (!$this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class)->verify($user->getPasswordHash(), $password)) {
            throw InvalidUser::wrongPassword();
        }
        $newEmail = User::normalizeEmail($newEmail);
        if ($newEmail === $user->getEmail()) {
            throw InvalidUser::sameEmail();
        }
        // The request pending before goes either way: whether its link still works tells nothing
        // of the new address.
        $this->emailChanges->cancel($user->getId());
        // Taken: no link, and the same answer, so that the page tells no member who has an account.
        if (null !== $this->users->findByEmail($newEmail)) {
            return null;
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = new \DateTimeImmutable();
        $expiresAt = $now->modify(self::EMAIL_CHANGE_LIFETIME);
        $this->emailChanges->replace($user->getId(), $newEmail, hash('sha256', $token), $now, $expiresAt);

        return new EmailChange($user->getEmail(), $newEmail, $token, $expiresAt, self::mailLocale($user->getLocale()), $user->getFormats());
    }

    public function openEmailChange(string $token): ?array
    {
        $pending = $this->emailChanges->pending(hash('sha256', $token), new \DateTimeImmutable());
        $user = null === $pending ? null : $this->users->findByEmail($pending['email']);

        return null !== $pending && null !== $user && $user->isActive() ? $pending : null;
    }

    public function confirmEmailChange(string $token): ChangedEmail
    {
        $pending = $this->openEmailChange($token) ?? throw InvalidUser::emailChangeNotFound();

        return $this->transactions->run(function () use ($token, $pending): ChangedEmail {
            // Used first: of two requests with the same link, one only goes on.
            if (!$this->emailChanges->use(hash('sha256', $token), new \DateTimeImmutable())) {
                throw InvalidUser::emailChangeNotFound();
            }
            // Taken since the request (an account made, another change confirmed).
            if (null !== $this->users->findByEmail($pending['new_email'])) {
                throw InvalidUser::emailTaken($pending['new_email']);
            }
            $user = $this->user($pending['email']);
            $user->changeEmail($pending['new_email'], new \DateTimeImmutable());
            // A trusted device is remembered by the address: asked for the code again.
            $user->forgetTrustedDevices();
            $this->users->save($user);
            $userId = $user->getId()->toRfc4122();
            // The sessions and remember-me cookies name the old address: they end; the member
            // signs in with the new one.
            $this->sessions->revokeAll($userId);
            $this->rememberMeTokens->deleteFor($pending['email']);
            // A reset or welcome link went to the old address: whoever reads it now can't use it.
            $this->passwordResets->cancel($user->getId());
            $this->events->dispatch(new AccountEmailChanged($pending['email'], $user->getEmail(), $userId));

            return new ChangedEmail($pending['email'], $user->getEmail(), self::mailLocale($user->getLocale()));
        });
    }

    private static function mailLocale(?string $locale): ?string
    {
        return Profile::AUTO_LOCALE === $locale ? null : $locale;
    }

    private function user(string $email): User
    {
        return $this->users->findByEmail(User::normalizeEmail($email)) ?? throw InvalidUser::notFound($email);
    }
}
