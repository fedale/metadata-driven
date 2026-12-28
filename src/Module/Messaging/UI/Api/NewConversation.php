<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

/**
 * The body of POST /api/v1/conversations. Its texts are checked by Conversations, as a page's.
 */
final readonly class NewConversation
{
    /**
     * @param list<string> $to the ids of the members to write to
     */
    public function __construct(
        public array $to,
        /** The first message. */
        public string $body,
        /** A group's; null with one member: the conversation held with them already, if any. */
        public ?string $name = null,
    ) {
    }
}
