<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Definition;

use App\Module\Preference\Contract\Preference;

/**
 * The first day of the week of a workspace or of the system.
 */
final class WeekStartSetting extends FormatSetting
{
    protected function preference(): Preference
    {
        return Preference::WeekStart;
    }
}
