<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Handler;

use App\Module\Metadata\Application\Command\RestrictFieldCommand;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Event\FieldRestrictionChanged;
use App\Module\Metadata\Contract\Event\MetadataChanged;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Domain\Exception\InvalidMetadataDefinition;
use App\Module\Metadata\Domain\Model\ObjectDefinition;
use App\Module\Metadata\Domain\Repository\ObjectDefinitionRepository;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Restricts a field for reading or writing, or lifts its restriction (phase 1 of
 * docs/internal/field-permissions-plan.md). No DDL: the field's permissions follow
 * (FieldRestrictionChanged), the record pipeline checks them.
 *
 * Refused: a computed field restricted for writing (nobody writes it), a required field without
 * a default (who may create records must fill it in), and, for reading, the object's label field
 * or a formula naming the records that reads it (it names a record wherever a relation points
 * at it).
 */
final class RestrictFieldHandler
{
    public function __construct(
        private readonly ObjectDefinitionRepository $objects,
        private readonly FieldTypeCatalogInterface $fieldTypes,
        private readonly EventDispatcherInterface $events,
        private readonly TransactionRunner $transactions,
    ) {
    }

    public function __invoke(RestrictFieldCommand $command): void
    {
        $this->transactions->run(function () use ($command): void {
            $object = $this->objects->findByName($command->objectName)
                ?? throw ObjectDefinitionNotFound::named($command->objectName);
            $field = $object->getField($command->fieldName);
            $restriction = $command->restriction;
            if ($field->getRestriction() === $restriction) {
                return;
            }

            if (null !== $restriction) {
                $type = $field->getType();
                if ($field->isSystem()) {
                    throw InvalidMetadataDefinition::invalidRestriction($command->fieldName, new Message('metadata.restriction.system', 'it belongs to the system'));
                }
                if (FieldRestriction::Write === $restriction && $this->fieldTypes->isComputed($type)) {
                    throw InvalidMetadataDefinition::invalidRestriction($command->fieldName, new Message('metadata.restriction.computed_write', 'it is computed, nobody writes it: restrict it for reading'));
                }
                if ($field->isRequired() && !$this->fieldTypes->isComputed($type) && null === $this->fieldTypes->defaultValue($type, $field->getSettings() + $this->fieldTypes->defaultSettings($type))) {
                    throw InvalidMetadataDefinition::invalidRestriction($command->fieldName, new Message('metadata.restriction.required', 'it is required: whoever may create records must fill it in. Give it a default first'));
                }
                if (FieldRestriction::Read === $restriction) {
                    $this->assertNotNaming($object->getLabelField(), $command->fieldName, $object);
                }
            }

            $object->restrictField($command->fieldName, $restriction);
            $this->objects->save($object);
            $this->events->dispatch(new FieldRestrictionChanged($command->objectName, $command->fieldName, $restriction));
        });
        $this->events->dispatch(new MetadataChanged($command->objectName));
    }

    /**
     * The label field names a record wherever a relation points at it: neither it nor a formula
     * it is that reads the field may be hidden.
     */
    private function assertNotNaming(?string $labelField, string $fieldName, ObjectDefinition $object): void
    {
        if (null === $labelField || !$object->hasField($labelField)) {
            return;
        }
        $label = $object->getField($labelField);
        $reads = $labelField === $fieldName
            || \in_array($fieldName, $this->fieldTypes->computedReferences($object->getName(), $label->getType(), $label->getSettings()), true);
        if ($reads) {
            throw InvalidMetadataDefinition::invalidRestriction($fieldName, new Message('metadata.restriction.label_field', 'it names the records of "%object%" wherever a relation points at them: choose another label field first', ['object' => $object->getName()]));
        }
    }
}
