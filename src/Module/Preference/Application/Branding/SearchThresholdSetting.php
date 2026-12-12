<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\Dto\Branding;
use Fedale\SettingBundle\Scoped\SettingType;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * From how many objects (or forms) a Records page shows a search box over them; none, the
 * application's default (Branding::DEFAULT_SEARCH_THRESHOLD).
 */
final class SearchThresholdSetting extends BrandingSetting
{
    public function key(): string
    {
        return 'search_threshold';
    }

    public function type(): SettingType
    {
        return SettingType::Int;
    }

    public function label(): string
    {
        return 'layout.search_threshold';
    }

    public function constraints(): array
    {
        return [new Assert\Range(min: 0, max: Branding::MAX_SEARCH_THRESHOLD)];
    }
}
