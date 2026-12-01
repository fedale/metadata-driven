<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security;

use App\Module\Preference\Contract\AccountPreferencesInterface;
use App\Module\Preference\Contract\Preference;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The signed-in account's choices, for the Preference module: as the session's user carries them,
 * reloaded from the profile on every request.
 */
final class SignedInAccountPreferences implements AccountPreferencesInterface
{
    public function __construct(private readonly Security $security)
    {
    }

    public function chosen(Preference $preference): ?string
    {
        $user = $this->security->getUser();
        if (!$user instanceof SecurityUser) {
            return null;
        }

        return match ($preference) {
            Preference::Theme => $user->getTheme(),
            Preference::Locale => $user->getLocale(),
            default => $user->getFormats()[$preference->value] ?? null,
        };
    }
}
