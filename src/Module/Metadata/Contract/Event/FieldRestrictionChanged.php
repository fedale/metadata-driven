<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Event;

use App\Module\Metadata\Contract\Dto\FieldRestriction;

/**
 * Dispatched inside the transaction restricting a field, or lifting its restriction: the
 * field's permissions follow (made, or removed).
 */
final readonly class FieldRestrictionChanged
{
    public function __construct(
        public string $objectName,
        public string $fieldName,
        public ?FieldRestriction $restriction,
    ) {
    }
}
