<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Handler;

use App\Module\Metadata\Application\Command\ConfigureObjectLabelCommand;
use App\Module\Metadata\Application\RestrictedLabels;
use App\Module\Metadata\Contract\Event\MetadataChanged;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Domain\Exception\FieldUse;
use App\Module\Metadata\Domain\Exception\InvalidMetadataDefinition;
use App\Module\Metadata\Domain\Repository\ObjectDefinitionRepository;
use App\Shared\Transaction\TransactionRunner;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Chooses the field that names the records of an object (relations, lookups, links).
 */
final class ConfigureObjectLabelHandler
{
    public function __construct(
        private readonly ObjectDefinitionRepository $objects,
        private readonly FieldTypeCatalogInterface $fieldTypes,
        private readonly EventDispatcherInterface $events,
        private readonly TransactionRunner $transactions,
        private readonly RestrictedLabels $labels,
    ) {
    }

    public function __invoke(ConfigureObjectLabelCommand $command): void
    {
        $this->transactions->run(function () use ($command): void {
            $object = $this->objects->findByName($command->objectName)
                ?? throw ObjectDefinitionNotFound::named($command->objectName);

            $field = $command->field;
            if (null !== $field && $object->hasField($field) && $this->fieldTypes->isWriteOnly($object->getField($field)->getType())) {
                throw InvalidMetadataDefinition::writeOnlyField($field, FieldUse::Label);
            }
            if (null !== $field && $object->hasField($field) && $object->getField($field)->isManyToMany()) {
                throw InvalidMetadataDefinition::manyToManyField($field, FieldUse::Label);
            }
            if (null !== $field && $object->hasField($field) && !$this->fieldTypes->isSortable($type = $object->getField($field)->getType())) {
                throw InvalidMetadataDefinition::noTextValue($field, $type, FieldUse::Label);
            }
            // A formula or a rollup reading a field restricted for reading, of this object or of
            // another one, is no label either: the domain sees the field itself only.
            $restricted = null === $field || !$object->hasField($field) ? null : $this->labels->newlyRestricted([$command->objectName => $field]);
            if (null !== $restricted && $restricted['restricted'] !== $command->objectName.'.'.$field) {
                throw InvalidMetadataDefinition::labelReadsRestricted($command->objectName, $field, $restricted['restricted']);
            }
            $object->useAsLabel($field);
            $this->objects->save($object);
        });
        $this->events->dispatch(new MetadataChanged($command->objectName));
    }
}
