<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

/**
 * The body of POST /api/v1/conversations/<id>/participants.
 */
final readonly class NewParticipants
{
    /**
     * @param list<string> $members their ids
     */
    public function __construct(
        public array $members,
    ) {
    }
}
