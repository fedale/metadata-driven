<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Exception;

use App\Shared\Message\Message;

/**
 * What the portal refuses to do, with the reason to show (translated by MessageTranslator).
 */
final class PortalRefused extends \DomainException
{
    public function __construct(
        public readonly Message $text,
        ?\Throwable $previous = null,
    ) {
        parent::__construct((string) $text, 0, $previous);
    }
}
