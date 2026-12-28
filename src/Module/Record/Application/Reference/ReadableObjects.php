<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Reference;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The objects whose records the reader may read, their labels in the reader's language.
 */
final readonly class ReadableObjects
{
    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
    ) {
    }

    /**
     * @return array<string, ObjectDefinitionDto> by id, by label
     */
    public function all(): array
    {
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            if ($this->access->canRecords($object->name, RecordAction::Read)) {
                $objects[$object->id] = $object;
            }
        }
        uasort($objects, static fn (ObjectDefinitionDto $a, ObjectDefinitionDto $b): int => strcasecmp($a->labelPlural, $b->labelPlural));

        return $objects;
    }
}
