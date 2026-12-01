<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\BrandingFile;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A file of the branding: the name it is stored under, <hash>.<ext>, an extension of its kind.
 */
abstract class FileSetting extends BrandingSetting
{
    abstract protected function file(): BrandingFile;

    public function key(): string
    {
        return $this->file()->value;
    }

    public function constraints(): array
    {
        return [new Assert\Regex(\sprintf('/^[0-9a-f]{16}\.(%s)$/', implode('|', $this->file()->extensions())))];
    }
}
