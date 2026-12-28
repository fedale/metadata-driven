<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

/**
 * The body of PATCH /api/v1/conversations/<id>.
 */
final readonly class ConversationChange
{
    public function __construct(
        public string $name,
    ) {
    }
}
