<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Signing out of a portal leads back to that portal's sign-in, /portal/<object>/login: the
 * firewall's logout target can't name the object, which is in the address.
 */
#[AsEventListener(dispatcher: 'security.event_dispatcher.portal')]
final class PortalLogoutTarget
{
    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $object = $event->getRequest()->attributes->get('object');
        if (\is_string($object) && '' !== $object) {
            $event->setResponse(new RedirectResponse($this->urls->generate(PortalLoginAuthenticator::LOGIN_ROUTE, ['object' => $object])));
        }
    }
}
