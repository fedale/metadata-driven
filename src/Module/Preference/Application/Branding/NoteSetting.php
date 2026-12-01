<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The workspace's public note, shown on its sign-in page: Markdown, 500 characters at most.
 */
final class NoteSetting extends BrandingSetting
{
    public const int MAX_LENGTH = 500;

    public function key(): string
    {
        return 'note';
    }

    public function constraints(): array
    {
        return [new Assert\Length(max: self::MAX_LENGTH)];
    }
}
