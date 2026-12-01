<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Event;

/**
 * The settings of a computed field (a formula) changed: its generated column is made again.
 * Dispatched inside the transaction that persists them: a listener that throws rolls the change
 * back.
 */
final readonly class ComputedFieldChanged
{
    public function __construct(
        public string $objectName,
        public string $fieldName,
    ) {
    }
}
