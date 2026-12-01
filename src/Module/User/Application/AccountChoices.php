<?php

declare(strict_types=1);

namespace App\Module\User\Application;

/**
 * The signed-in user's own choices of theme, language and formats, as the session carries them (reloaded on
 * every request). Implemented by the security user (Infrastructure), which the UI layer does not see.
 */
interface AccountChoices
{
    /** light, dark or auto; null: inherited from the workspace or the system. */
    public function getTheme(): ?string;

    /** An enabled locale or auto; null: inherited from the workspace or the system. */
    public function getLocale(): ?string;

    /**
     * The formats of dates, times and numbers: Profile::FORMATS => a value or auto, null: inherited.
     *
     * @return array<string, string|null>
     */
    public function getFormats(): array;
}
