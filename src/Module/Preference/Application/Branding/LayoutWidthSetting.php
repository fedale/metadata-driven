<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\LayoutWidth;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * How wide the workspace's pages grow at most: a LayoutWidth's value; none, the standard width.
 */
final class LayoutWidthSetting extends BrandingSetting
{
    public function key(): string
    {
        return 'layout_width';
    }

    public function label(): string
    {
        return 'layout.width';
    }

    public function constraints(): array
    {
        return [new Assert\Choice(choices: array_column(LayoutWidth::cases(), 'value'))];
    }
}
