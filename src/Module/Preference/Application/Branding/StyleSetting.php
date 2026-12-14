<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\PageStyle;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The style of the workspace's pages (palette and typeface): a PageStyle's value; none, the
 * standard style.
 */
final class StyleSetting extends BrandingSetting
{
    public function key(): string
    {
        return 'style';
    }

    public function constraints(): array
    {
        return [new Assert\Choice(choices: array_column(PageStyle::cases(), 'value'))];
    }
}
