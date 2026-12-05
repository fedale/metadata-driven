<?php

declare(strict_types=1);

namespace App\Module\User\Application\Deletion;

use App\Module\User\Application\Photo\AccountPhotos;
use App\Module\User\Application\Session\RememberMeTokens;
use App\Module\User\Application\Session\UserSessions;
use App\Module\User\Contract\Event\AccountDeleting;
use App\Module\User\Contract\Event\AccountDeletionRequested;
use App\Module\User\Domain\Exception\InvalidUser;
use App\Module\User\Domain\Model\User;
use App\Module\User\Domain\Repository\InvitationRepository;
use App\Module\User\Domain\Repository\UserRepository;
use App\Shared\Mail\Mail;
use App\Shared\Mail\Mailer;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\Message;
use App\Shared\Workspace\WorkspaceSessions;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Deleting an account for good (docs/access.md, "Deleting your account"): by its owner on the
 * account page, with its email typed and its password; or by a system admin from the command line
 * (user:delete).
 *
 * Refused while it is the only system admin, or while a module refuses (AccountDeletionRequested:
 * the only super admin of a workspace). Then, in this order: its sessions and "keep me signed in"
 * tokens, what the modules keep of it (AccountDeleting: RBAC assignments, notifications, personal API tokens), the
 * invitations to its email, its photo, the account itself (and with it, in the database, its
 * profile, memberships, password resets, backup codes); last an email to the address.
 */
final class AccountDeletion
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly InvitationRepository $invitations,
        private readonly UserSessions $sessions,
        private readonly RememberMeTokens $rememberMeTokens,
        private readonly AccountPhotos $photos,
        private readonly WorkspaceSessions $workspaceSessions,
        private readonly EventDispatcherInterface $events,
        private readonly PasswordHasherFactoryInterface $hashers,
        // config/packages/rate_limiter.yaml: the same tries as changing the password.
        private readonly RateLimiterFactoryInterface $passwordChangeLimiter,
        private readonly Mailer $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * By the account's owner: the email typed again, as a confirmation, and the password.
     */
    public function deleteOwn(string $email, string $typedEmail, #[\SensitiveParameter] string $password): void
    {
        $user = $this->user($email);
        if (mb_strtolower(trim($typedEmail)) !== $user->getEmail()) {
            throw InvalidUser::deletionEmailMismatch();
        }
        // The try taken before the check: concurrent requests can't make more.
        if (!$this->passwordChangeLimiter->create($user->getEmail())->consume()->isAccepted()) {
            throw InvalidUser::tooManyTries();
        }
        if (!$this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class)->verify($user->getPasswordHash(), $password)) {
            throw InvalidUser::wrongPassword();
        }
        $this->delete($user);
    }

    /**
     * By a system admin, from the command line: no password, the same refusals.
     */
    public function deleteByAdmin(string $email): void
    {
        $this->delete($this->user($email));
    }

    private function delete(User $user): void
    {
        $email = $user->getEmail();
        $userId = $user->getId()->toRfc4122();
        $locale = $user->getLocale();

        $request = new AccountDeletionRequested($email, $userId);
        if ($user->isSystemAdmin() && 1 === \count($this->users->systemAdmins())) {
            $request->refuse(new Message('user.deletion.only_system_admin', 'It is the only system admin: make another one first (system:admin grant).'));
        }
        $this->events->dispatch($request);
        if ([] !== $request->refusals()) {
            throw InvalidUser::cannotDelete($request->refusals());
        }

        $this->sessions->revokeAll($userId);
        $this->rememberMeTokens->deleteFor($email);
        $this->events->dispatch(new AccountDeleting($email, $userId));
        $this->workspaceSessions->asSystem(fn () => $this->invitations->removeAllTo($email));
        $photo = $user->getPhoto();
        // Loaded again: the modules' work switched workspaces, which clears the entity manager.
        $this->users->delete($this->user($email));
        if (null !== $photo) {
            $this->photos->delete($userId, $photo);
        }

        try {
            $this->mailer->send(new Mail($email, 'account_deleted', 'account_deleted.subject', locale: $locale));
        } catch (MailNotSent $e) {
            // The account is gone all the same: the email is a courtesy.
            $this->logger->error('The email telling {email} their account was deleted could not be sent: {reason}', ['email' => $email, 'reason' => $e->getMessage()]);
        }
    }

    private function user(string $email): User
    {
        return $this->users->findByEmail(User::normalizeEmail($email)) ?? throw InvalidUser::notFound($email);
    }
}
