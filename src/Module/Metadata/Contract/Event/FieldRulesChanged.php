<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Event;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;

/**
 * Dispatched inside the transaction making a field required or unique, or no longer, once the
 * definition is saved: the schema builds or drops the unique index. A listener that throws (the
 * index cannot be built) rolls the change back.
 */
final readonly class FieldRulesChanged
{
    /**
     * @param ObjectDefinitionDto $before the object of the field, before the change
     */
    public function __construct(
        public ObjectDefinitionDto $before,
        public string $fieldName,
    ) {
    }
}
