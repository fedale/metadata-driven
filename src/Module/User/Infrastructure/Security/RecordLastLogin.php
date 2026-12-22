<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security;

use App\Module\User\Domain\Repository\UserRepository;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

#[AsEventListener]
final class RecordLastLogin
{
    public function __construct(
        private readonly UserRepository $users,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        // Recorded once the second factor is given, if the account asks for one.
        // A member only: every firewall dispatches the event, the portal's too (whose users'
        // identifiers are no emails anyway).
        if ($event->getAuthenticatedToken() instanceof TwoFactorTokenInterface || !$event->getUser() instanceof SecurityUser) {
            return;
        }
        $user = $this->users->findByEmail($event->getUser()->getUserIdentifier());
        if (null !== $user) {
            $user->recordLogin(new \DateTimeImmutable());
            $this->users->save($user);
        }
    }
}
