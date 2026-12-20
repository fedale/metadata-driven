<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI\Twig;

use App\Module\Assistant\UI\AssistantAccess;
use Twig\Attribute\AsTwigFunction;

/**
 * assistant_available(): whether the pages show the assistant's button and panel to the member.
 */
final readonly class AssistantExtension
{
    public function __construct(
        private AssistantAccess $access,
    ) {
    }

    #[AsTwigFunction('assistant_available')]
    public function available(): bool
    {
        return $this->access->available();
    }
}
