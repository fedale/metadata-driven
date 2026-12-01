<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The workspace's colour: #rrggbb, lower case.
 */
final class ColorSetting extends BrandingSetting
{
    public function key(): string
    {
        return 'color';
    }

    public function constraints(): array
    {
        return [new Assert\Regex('/^#[0-9a-f]{6}$/')];
    }
}
