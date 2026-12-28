<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Twig;

use App\Module\Messaging\Domain\Model\Emoji;
use Twig\Attribute\AsTwigFunction;

final class EmojiPicker
{
    /**
     * @return array<string, list<string>>
     */
    #[AsTwigFunction('emoji_groups')]
    public function groups(): array
    {
        return Emoji::groups();
    }

    /**
     * @return list<string>
     */
    #[AsTwigFunction('emoji_quick')]
    public function quick(): array
    {
        return Emoji::QUICK;
    }
}
