<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferencesInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Switches the request to its language: the signed-in user's, else the workspace's, else the
 * system's (docs/settings.md). Automatic, at whichever level, leaves the browser's.
 *
 * Runs after the firewall (priority 8), which knows the user, and after the workspace is known from
 * the host (HostWorkspaceListener): by then the locale listener has set the browser's language
 * (Accept-Language) and the locale-aware services follow it, so the switch goes through
 * LocaleSwitcher, which updates them all. Before signing in too: the sign-in page is in the
 * workspace's language.
 */
final class UserLocale
{
    public function __construct(
        private readonly Security $security,
        private readonly LocaleSwitcher $locales,
        private readonly PreferencesInterface $preferences,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
    public function onRequest(RequestEvent $event): void
    {
        $user = $this->security->getUser();
        $locale = $this->preferences->resolve(Preference::Locale, $user instanceof SecurityUser ? $user->getLocale() : null);
        if ($locale->isAuto()) {
            return;
        }
        $event->getRequest()->setLocale($locale->value);
        $this->locales->setLocale($locale->value);
    }
}
