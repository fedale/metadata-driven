<?php

declare(strict_types=1);

namespace App\Module\Messaging\Contract\Exception;

use App\Shared\Message\Message;

/**
 * A workflow's message that can't be sent, and why.
 */
final class WorkflowMessageRefused extends \DomainException
{
    public function __construct(
        public readonly Message $reason,
        ?\Throwable $previous = null,
    ) {
        parent::__construct((string) $reason, 0, $previous);
    }
}
