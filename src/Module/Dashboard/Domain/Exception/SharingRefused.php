<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Exception;

use App\Shared\Message\Message;

/**
 * A dashboard that can't be shared with whom was asked.
 */
final class SharingRefused extends \DomainException
{
    public function __construct(
        public readonly Message $reason,
    ) {
        parent::__construct((string) $reason);
    }
}
