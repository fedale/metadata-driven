<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI\Request;

/**
 * The member's yes or no to the calls waiting.
 */
final readonly class AssistantDecision
{
    public function __construct(
        public bool $allowed = false,
    ) {
    }
}
