<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\Session;

use App\Module\User\Application\Session\SessionPolicy;
use App\Module\User\Application\Session\SessionRecord;
use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Application\Session\UserSessions;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

/**
 * Every sign-in is a session of the registry. A sign-in with a password (the form, its
 * confirmation, or the code's: an invitation accepted, a password changed) starts one; with one
 * session per account it revokes every other one of the account.
 *
 * A sign-in from a "keep me signed in" cookie, or one in a browser already signed in, is the same
 * browser going on: it takes its session again, as long as that one is not revoked.
 *
 * Priority -48: after the remember-me badge is enabled (-32), before its cookie is made (-64,
 * linked to the session by LinkRememberMeToken).
 */
#[AsEventListener(priority: -48)]
final class RegisterSessionOnLogin
{
    /** The cookie's name: Symfony's default, which security.yaml keeps. */
    public const string REMEMBER_ME_COOKIE = 'REMEMBERME';

    public function __construct(
        private readonly SessionPolicy $policy,
        private readonly SessionRegistry $registry,
        private readonly UserSessions $sessions,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        // The password is right, the second factor still to come (scheb/2fa-bundle): the sign-in is
        // complete, and the session registered, on the code's own LoginSuccessEvent.
        if (!$user instanceof SecurityUser || $event->getAuthenticatedToken() instanceof TwoFactorTokenInterface) {
            return;
        }
        $authenticator = $event->getAuthenticator();
        if ($authenticator instanceof TraceableAuthenticator) {
            $authenticator = $authenticator->getAuthenticator();
        }
        $now = $this->policy->now();
        // Symfony calls a cookie's sign-in interactive too: told apart by its authenticator.
        $fromCookie = $authenticator instanceof RememberMeAuthenticator;

        // The same browser signed in again: by the code, its account changed (AccountController),
        // or by its cookie once its PHP session expired. Its session goes on, unless it was revoked
        // (a password changed revokes them all).
        $previous = $event->getPreviousToken()?->getUser();
        $series = $fromCookie ? self::rememberMeSeries($event->getRequest()) : null;
        $session = match (true) {
            $previous instanceof SecurityUser && null !== $previous->getSessionId() => $this->registry->find($previous->getSessionId()),
            null !== $series => $this->registry->findByRememberMeSeries($series),
            default => null,
        };
        if (null !== $session && !$session->isRevoked() && $session->userId === $user->getId()) {
            $this->registry->touch($session->id, $now, $this->policy->activeUntil($fromCookie));
            $user->attachSession($session->id, $now);

            return;
        }

        $badge = $event->getPassport()->getBadge(RememberMeBadge::class);
        $rememberMe = $fromCookie || ($badge instanceof RememberMeBadge && $badge->isEnabled());
        $id = $this->start($user, $event->getRequest(), $rememberMe);
        // A cookie of before the registry is no new sign-in: it signs no one else out.
        if ($this->policy->isSingleSession() && !$fromCookie) {
            $this->sessions->revokeAll($user->getId(), $id);
        }
    }

    private function start(SecurityUser $user, Request $request, bool $rememberMe): string
    {
        $now = $this->policy->now();
        $id = $this->policy->newId();
        $this->registry->start(new SessionRecord(
            $id,
            $user->getId(),
            '' === $user->getWorkspaceId() ? null : $user->getWorkspaceId(),
            $now,
            $now,
            $this->policy->activeUntil($rememberMe),
            ip: $this->policy->truncateIp($request->getClientIp()),
            userAgent: $this->policy->truncateUserAgent($request->headers->get('User-Agent')),
        ));
        $user->attachSession($id, $now);

        return $id;
    }

    /**
     * The series of the "keep me signed in" cookie the request came with.
     */
    public static function rememberMeSeries(Request $request): ?string
    {
        $cookie = $request->cookies->get(self::REMEMBER_ME_COOKIE);
        if (!\is_string($cookie)) {
            return null;
        }
        try {
            $series = explode(':', RememberMeDetails::fromRawCookie($cookie)->getValue(), 2)[0];
        } catch (\Throwable) {
            return null;
        }

        return '' === $series ? null : $series;
    }
}
