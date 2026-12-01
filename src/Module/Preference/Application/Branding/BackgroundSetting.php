<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\BrandingFile;

final class BackgroundSetting extends FileSetting
{
    protected function file(): BrandingFile
    {
        return BrandingFile::Background;
    }
}
