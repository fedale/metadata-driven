<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid\Setting;

/**
 * What a record grid says when its filters find nothing.
 */
final class EmptyTextUiSetting extends LocalizedTextUiSetting
{
    public function key(): string
    {
        return 'empty_text';
    }

    protected function option(): string
    {
        return 'emptyText';
    }
}
