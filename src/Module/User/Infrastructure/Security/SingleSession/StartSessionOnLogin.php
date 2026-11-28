<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\SingleSession;

use App\Module\User\Application\SingleSession\SingleSessionPolicy;
use App\Module\User\Domain\Repository\UserRepository;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * One session per account: a sign-in (the form, its confirmation, or the code's: an invitation
 * accepted, a password changed) renews the account's stamp, which signs every other session out at
 * its next request (SecurityUser::isEqualTo()) and makes their "keep me signed in" cookies useless
 * (a signature property).
 *
 * A sign-in from such a cookie is the same session going on: it keeps the stamp, and may be in use
 * as long as its renewed cookie.
 *
 * Priority -48: after the remember-me badge is enabled (-32), before its cookie is signed (-64)
 * with the new stamp.
 */
#[AsEventListener(priority: -48)]
final class StartSessionOnLogin
{
    public function __construct(
        private readonly SingleSessionPolicy $policy,
        private readonly UserRepository $users,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$this->policy->isEnabled() || !$user instanceof SecurityUser) {
            return;
        }
        $account = $this->users->findByEmail($user->getUserIdentifier());
        if (null === $account) {
            return;
        }

        $authenticator = $event->getAuthenticator();
        if ($authenticator instanceof TraceableAuthenticator) {
            $authenticator = $authenticator->getAuthenticator();
        }
        if ($authenticator instanceof InteractiveAuthenticatorInterface && $authenticator->isInteractive()) {
            $badge = $event->getPassport()->getBadge(RememberMeBadge::class);
            $stamp = $this->policy->newStamp();
            $activeUntil = $this->policy->activeUntil($badge instanceof RememberMeBadge && $badge->isEnabled());
            $account->startSession($stamp, $activeUntil);
            $user->renewSession($stamp, $activeUntil);
        } else {
            $account->extendSession($user->getSessionStamp(), $this->policy->activeUntil(true));
        }
        $this->users->save($account);
    }
}
