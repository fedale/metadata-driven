<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

use App\Module\Access\Contract\RecordAction;

/**
 * Records an upgrade writes, of an object the instance already has (its name as it is here now).
 */
final readonly class RecordsWritten
{
    /**
     * @param string $where the document that asks for it
     */
    public function __construct(
        public string $object,
        public RecordAction $action,
        public string $where,
    ) {
    }
}
