<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Twig;

use App\Module\Preference\Application\SettingsAdministration;
use Twig\Attribute\AsTwigFunction;

/**
 * A free-form setting's value as the console's list shows it: true or false, JSON for a list.
 */
final class SettingText
{
    #[AsTwigFunction('setting_text')]
    public function text(mixed $value): string
    {
        return SettingsAdministration::write($value);
    }
}
