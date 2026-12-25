<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Event;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;

/**
 * Dispatched inside the transaction forgetting an object for good: the listeners drop its table and
 * its permissions.
 */
final readonly class ObjectDefinitionPurged
{
    /**
     * @param ObjectDefinitionDto       $object the object, as it was
     * @param list<ObjectDefinitionDto> $with   the objects purged in the same go, each with an event of its
     *                                          own: they may point at it
     */
    public function __construct(
        public ObjectDefinitionDto $object,
        public array $with = [],
    ) {
    }
}
