<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Move;

/**
 * The record is no longer where the board showed it: moved, deleted, or out of the reader's sight.
 */
final class RecordOutOfDate extends \DomainException
{
}
