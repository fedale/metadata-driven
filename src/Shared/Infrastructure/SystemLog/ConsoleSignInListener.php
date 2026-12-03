<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog;

use App\Shared\SystemLog\SystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use App\Shared\Workspace\SystemConsole;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * The sign-ins to the system console, accepted and refused, in the system admins' log: a guessed
 * password there is worth knowing about. A workspace's sign-ins are not the system's.
 *
 * Accepted means the password was: an account with two-factor authentication still has its code
 * to give (`twoFactorPending`).
 */
final class ConsoleSignInListener
{
    public function __construct(private readonly SystemAdminLog $log)
    {
    }

    #[AsEventListener]
    public function onSuccess(LoginSuccessEvent $event): void
    {
        if (true !== $event->getRequest()->attributes->get(SystemConsole::REQUEST_ATTRIBUTE)) {
            return;
        }
        $token = $event->getAuthenticatedToken();
        $this->log->record('console.signed_in', subject: ['email' => $token->getUserIdentifier()], details: [
            'twoFactorPending' => $token instanceof TwoFactorTokenInterface,
        ]);
    }

    #[AsEventListener]
    public function onFailure(LoginFailureEvent $event): void
    {
        if (true !== $event->getRequest()->attributes->get(SystemConsole::REQUEST_ATTRIBUTE)) {
            return;
        }
        $badge = $event->getPassport()?->hasBadge(UserBadge::class) ? $event->getPassport()->getBadge(UserBadge::class) : null;
        $this->log->record(
            'console.signed_in',
            subject: ['email' => $badge instanceof UserBadge ? $badge->getUserIdentifier() : null],
            outcome: SystemAdminOutcome::Refused,
            details: ['reason' => $event->getException()->getMessageKey()],
        );
    }
}
