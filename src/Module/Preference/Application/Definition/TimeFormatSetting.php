<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Definition;

use App\Module\Preference\Contract\Preference;

/**
 * The time format of a workspace or of the system.
 */
final class TimeFormatSetting extends FormatSetting
{
    protected function preference(): Preference
    {
        return Preference::TimeFormat;
    }
}
