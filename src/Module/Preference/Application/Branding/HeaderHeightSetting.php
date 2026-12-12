<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\HeaderHeight;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * How tall the workspace's header is at least: a HeaderHeight's value; none, the standard height.
 */
final class HeaderHeightSetting extends BrandingSetting
{
    public function key(): string
    {
        return 'header_height';
    }

    public function label(): string
    {
        return 'layout.header_height';
    }

    public function constraints(): array
    {
        return [new Assert\Choice(choices: array_column(HeaderHeight::cases(), 'value'))];
    }
}
