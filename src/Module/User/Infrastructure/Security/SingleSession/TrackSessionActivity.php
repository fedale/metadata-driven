<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\SingleSession;

use App\Module\User\Application\SingleSession\SingleSessionPolicy;
use App\Module\User\Domain\Repository\UserRepository;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * One session per account: a request of the current session pushes back until when it may be in
 * use (its idle lifetime from now). Written once a minute at most: the user reloaded for the
 * request carries the date, so the other requests read nothing more.
 *
 * Priority 4: after the firewall (8) has refreshed the session's user.
 */
#[AsEventListener(priority: 4)]
final class TrackSessionActivity
{
    private const int WRITE_EVERY_SECONDS = 60;

    public function __construct(
        private readonly SingleSessionPolicy $policy,
        private readonly TokenStorageInterface $tokens,
        private readonly UserRepository $users,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->policy->isEnabled() || !$event->getRequest()->hasPreviousSession()) {
            return;
        }
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof SecurityUser || '' === $user->getSessionStamp()) {
            return;
        }

        $activeUntil = $this->policy->activeUntil();
        $current = $user->getSessionActiveUntil();
        if (null !== $current && $current->getTimestamp() > $activeUntil->getTimestamp() - self::WRITE_EVERY_SECONDS) {
            return;
        }
        $account = $this->users->findByEmail($user->getUserIdentifier());
        if (null !== $account) {
            $account->extendSession($user->getSessionStamp(), $activeUntil);
            $this->users->save($account);
        }
    }
}
