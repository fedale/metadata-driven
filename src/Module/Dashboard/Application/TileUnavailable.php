<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Shared\Message\Message;

/**
 * A tile that has nothing to show its reader. Why is for who manages the dashboards: a reader is
 * only told that it is not available.
 */
final class TileUnavailable extends \RuntimeException
{
    public function __construct(
        public readonly string|Message $reason,
        ?\Throwable $previous = null,
    ) {
        parent::__construct((string) $reason, 0, $previous);
    }
}
