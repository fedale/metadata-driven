<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\Session;

use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * A sign-in with "keep me signed in": its session (RegisterSessionOnLogin) keeps the series of the
 * token just made, so that revoking the session deletes it, and that the cookie, signing in again
 * later, finds its session.
 *
 * Priority -96: after the cookie is made (-64), which waits in a request attribute for the response.
 */
#[AsEventListener(priority: -96)]
final class LinkRememberMeToken
{
    public function __construct(
        private readonly SessionRegistry $registry,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        $cookie = $event->getRequest()->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        if (!$user instanceof SecurityUser || $event->getAuthenticatedToken() instanceof TwoFactorTokenInterface || null === $user->getSessionId() || !$cookie instanceof Cookie || null === $cookie->getValue()) {
            return;
        }
        try {
            $series = explode(':', RememberMeDetails::fromRawCookie($cookie->getValue())->getValue(), 2)[0];
        } catch (\Throwable) {
            return;
        }
        if ('' !== $series) {
            $this->registry->attachRememberMe($user->getSessionId(), $series);
        }
    }
}
