<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid\Setting;

/**
 * The caption of an object's table: of one object, it has no meaning for them all.
 */
final class CaptionUiSetting extends LocalizedTextUiSetting
{
    public function key(): string
    {
        return 'caption';
    }

    public function supportsGlobal(): bool
    {
        return false;
    }

    protected function option(): string
    {
        return 'caption';
    }
}
