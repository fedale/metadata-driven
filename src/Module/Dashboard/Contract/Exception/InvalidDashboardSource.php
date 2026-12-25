<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Contract\Exception;

use App\Shared\Message\Message;
use App\Shared\Message\MessageList;

/**
 * A dashboard the app refuses: its name, or its definition.
 */
final class InvalidDashboardSource extends \DomainException
{
    /**
     * @param non-empty-list<Message> $problems
     */
    public function __construct(
        public readonly array $problems,
    ) {
        parent::__construct((string) new MessageList($problems, ' '));
    }
}
