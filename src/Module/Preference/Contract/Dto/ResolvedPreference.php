<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract\Dto;

use App\Module\Preference\Contract\PreferenceLevel;

/**
 * A preference's value for this request, and the level it comes from.
 */
final readonly class ResolvedPreference
{
    public function __construct(
        /** A value of the preference, or PreferencesInterface::AUTO. */
        public string $value,
        public PreferenceLevel $level,
    ) {
    }

    public function isAuto(): bool
    {
        return 'auto' === $this->value;
    }
}
