<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Exception;

use App\Shared\Message\Message;

/**
 * What a participant asked can't be done: said to them.
 */
final class MessagingRefused extends \DomainException
{
    public function __construct(
        public readonly Message $reason,
        /** A limit a minute reached: the same is taken a moment later. */
        public readonly bool $tooFast = false,
    ) {
        parent::__construct((string) $reason);
    }
}
