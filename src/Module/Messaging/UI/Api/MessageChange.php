<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

/**
 * The body of PATCH /api/v1/messages/<id>.
 */
final readonly class MessageChange
{
    public function __construct(
        public string $body,
    ) {
    }
}
