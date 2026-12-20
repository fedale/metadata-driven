<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI\Request;

use App\Module\Assistant\Application\Conversations;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A member's message to the assistant.
 */
final readonly class AssistantMessage
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: Conversations::MAX_TEXT)]
        public string $text = '',
    ) {
    }
}
