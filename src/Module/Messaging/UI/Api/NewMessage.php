<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

/**
 * The body of POST /api/v1/conversations/<id>/messages.
 */
final readonly class NewMessage
{
    public function __construct(
        /** Markdown, what it names as tokens (@[member:<id>]). */
        public string $body,
        /** The id of the message it answers. */
        public ?string $replyTo = null,
    ) {
    }
}
