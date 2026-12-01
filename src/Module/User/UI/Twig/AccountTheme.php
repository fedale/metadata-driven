<?php

declare(strict_types=1);

namespace App\Module\User\UI\Twig;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferencesInterface;
use App\Module\User\Application\AccountChoices;
use App\Module\User\Contract\Dto\Profile;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;

/**
 * The colour theme of the page, set on <html> before the first paint (base.html.twig): the account's,
 * else the workspace's, else the system's (docs/settings.md). Before signing in, the browser's
 * md_theme cookie comes first: the toggle of the sign-in page, or the account's choice on this
 * browser.
 */
final class AccountTheme
{
    /** The browser's copy of the account's theme, for the pages before signing in. */
    public const string COOKIE = 'md_theme';

    public function __construct(
        private readonly Security $security,
        private readonly RequestStack $requests,
        private readonly PreferencesInterface $preferences,
    ) {
    }

    /**
     * light, dark, or auto (the device's: no theme forced).
     */
    #[AsTwigFunction('md_theme')]
    public function theme(): string
    {
        $user = $this->security->getUser();
        if ($user instanceof AccountChoices) {
            return $this->preferences->resolve(Preference::Theme, $user->getTheme())->value;
        }
        $cookie = $this->requests->getMainRequest()?->cookies->getString(self::COOKIE);

        return $this->preferences->resolve(Preference::Theme, \in_array($cookie, Profile::THEMES, true) ? $cookie : null)->value;
    }
}
