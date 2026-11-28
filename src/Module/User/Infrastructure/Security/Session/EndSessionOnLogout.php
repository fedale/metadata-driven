<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\Session;

use App\Module\User\Application\Session\UserSessions;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Signing out revokes the session's record (and its "keep me signed in" token, which Symfony
 * deletes too): it leaves the account's list, and the next sign-in, anywhere, asks nothing.
 */
#[AsEventListener]
final class EndSessionOnLogout
{
    public function __construct(
        private readonly UserSessions $sessions,
    ) {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if ($user instanceof SecurityUser && null !== $user->getSessionId()) {
            $this->sessions->revoke($user->getSessionId());
        }
    }
}
