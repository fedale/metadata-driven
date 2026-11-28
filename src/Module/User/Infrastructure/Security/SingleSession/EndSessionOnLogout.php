<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\SingleSession;

use App\Module\User\Application\SingleSession\SingleSessionPolicy;
use App\Module\User\Domain\Repository\UserRepository;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * One session per account: signing out leaves no session in use, so the next sign-in, anywhere,
 * asks for no confirmation.
 */
#[AsEventListener]
final class EndSessionOnLogout
{
    public function __construct(
        private readonly SingleSessionPolicy $policy,
        private readonly UserRepository $users,
    ) {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if (!$this->policy->isEnabled() || !$user instanceof SecurityUser) {
            return;
        }
        $account = $this->users->findByEmail($user->getUserIdentifier());
        if (null !== $account) {
            $account->endSession($user->getSessionStamp());
            $this->users->save($account);
        }
    }
}
