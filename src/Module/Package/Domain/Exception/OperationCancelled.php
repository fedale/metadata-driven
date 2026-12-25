<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Exception;

/**
 * The user stopped a trial, an install or an upgrade while it ran (OperationMonitor): nothing
 * of it stays.
 */
final class OperationCancelled extends \RuntimeException
{
}
