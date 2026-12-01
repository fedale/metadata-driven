<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Definition;

use App\Module\Preference\Contract\Preference;

/**
 * The date format of a workspace or of the system.
 */
final class DateFormatSetting extends FormatSetting
{
    protected function preference(): Preference
    {
        return Preference::DateFormat;
    }
}
