<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\Session;

use App\Module\User\Application\Session\SessionPolicy;
use App\Module\User\Application\Session\SessionRecord;
use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * A request of a session pushes back until when it may be in use (its idle lifetime from now),
 * once a minute at most: the provider read the record's last request with the user, so the other
 * requests write nothing.
 *
 * A session of before the registry, which has no record, gets one here: the token's user takes its
 * id, and the session stores it at the end of the request.
 *
 * Priority 4: after the firewall (8) has refreshed the session's user.
 */
#[AsEventListener(priority: 4)]
final class TrackSessionActivity
{
    private const int WRITE_EVERY_SECONDS = 60;

    public function __construct(
        private readonly SessionPolicy $policy,
        private readonly SessionRegistry $registry,
        private readonly TokenStorageInterface $tokens,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasPreviousSession()) {
            return;
        }
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        // Waiting for its second factor, a sign-in is no session yet.
        if (!$user instanceof SecurityUser || $token instanceof TwoFactorTokenInterface) {
            return;
        }

        $now = $this->policy->now();
        $id = $user->getSessionId();
        if (null === $id) {
            $id = $this->policy->newId();
            $this->registry->start(new SessionRecord(
                $id,
                $user->getId(),
                '' === $user->getWorkspaceId() ? null : $user->getWorkspaceId(),
                $now,
                $now,
                $this->policy->activeUntil(),
                rememberMeSeries: null,
                ip: $this->policy->truncateIp($request->getClientIp()),
                userAgent: $this->policy->truncateUserAgent($request->headers->get('User-Agent')),
            ));
            $user->attachSession($id, $now);

            return;
        }

        $lastSeenAt = $user->getSessionLastSeenAt();
        if (null !== $lastSeenAt && $now->getTimestamp() - $lastSeenAt->getTimestamp() < self::WRITE_EVERY_SECONDS) {
            return;
        }
        $this->registry->touch($id, $now, $this->policy->activeUntil());
    }
}
