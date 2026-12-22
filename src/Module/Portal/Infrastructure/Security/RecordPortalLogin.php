<?php

declare(strict_types=1);

namespace App\Module\Portal\Infrastructure\Security;

use App\Module\Portal\Application\Security\PortalUser;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Uid\Uuid;

/**
 * A portal identity's last sign-in, shown in the back office's Portal access panel. Every
 * firewall dispatches LoginSuccessEvent: only the portal's users are this listener's.
 */
#[AsEventListener]
final class RecordPortalLogin
{
    public function __construct(private readonly PortalIdentityRepository $identities)
    {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof PortalUser) {
            return;
        }
        $identity = $this->identities->find(Uuid::fromString($user->getId()));
        if (null !== $identity) {
            $identity->recordLogin(new \DateTimeImmutable());
            $this->identities->save($identity);
        }
    }
}
