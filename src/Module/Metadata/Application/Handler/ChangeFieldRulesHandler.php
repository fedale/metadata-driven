<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Handler;

use App\Module\Metadata\Application\Command\ChangeFieldRulesCommand;
use App\Module\Metadata\Application\Lifecycle\MetadataUsages;
use App\Module\Metadata\Contract\Event\FieldRulesChanged;
use App\Module\Metadata\Contract\Event\MetadataChanged;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\FieldRuleRecordsInterface;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Domain\Exception\FieldUse;
use App\Module\Metadata\Domain\Exception\InvalidMetadataDefinition;
use App\Module\Metadata\Domain\Model\FieldDefinition;
use App\Module\Metadata\Domain\Repository\ObjectDefinitionRepository;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Makes an existing field required or unique, or no longer. The Schema module builds or drops
 * its unique index in the same transaction; "required" is checked when a record is written, with
 * no DDL.
 *
 * A rule is added under the conditions of a new field (CreateFieldHandler), and only when the
 * records already follow it. The refusal says neither how many records break it nor their values:
 * whoever changes the model may not read them. A rule is taken away freely, unless a module finds
 * one record by the field (UniqueFieldDependentInterface).
 */
final class ChangeFieldRulesHandler
{
    public function __construct(
        private readonly ObjectDefinitionRepository $objects,
        private readonly FieldTypeCatalogInterface $fieldTypes,
        private readonly FieldRuleRecordsInterface $records,
        private readonly MetadataUsages $usages,
        private readonly MetadataRegistryInterface $metadata,
        private readonly EventDispatcherInterface $events,
        private readonly TransactionRunner $transactions,
    ) {
    }

    public function __invoke(ChangeFieldRulesCommand $command): void
    {
        $changed = $this->transactions->run(function () use ($command): bool {
            $object = $this->objects->findByName($command->objectName);
            if (null === $object || !$object->isActive()) {
                throw ObjectDefinitionNotFound::named($command->objectName);
            }
            $field = $object->getField($command->fieldName);
            $required = $command->required ?? $field->isRequired();
            $unique = $command->unique ?? $field->isUnique();
            if ($required === $field->isRequired() && $unique === $field->isUnique()) {
                return false;
            }
            if ($field->isSystem()) {
                throw InvalidMetadataDefinition::systemFieldTakeOver($command->fieldName);
            }
            if ($required && !$field->isRequired()) {
                $this->assertMayBeRequired($command->objectName, $field);
            }
            if ($unique && !$field->isUnique()) {
                $this->assertMayBeUnique($command->objectName, $field);
            }
            if (!$unique && $field->isUnique() && [] !== $uses = $this->usages->ofUniqueField($command->objectName, $command->fieldName)) {
                throw InvalidMetadataDefinition::uniqueFieldInUse($command->objectName, $command->fieldName, $uses);
            }

            $before = $this->metadata->getObject($command->objectName);
            $object->changeFieldRules($command->fieldName, $required, $unique);
            $this->objects->save($object);
            $this->events->dispatch(new FieldRulesChanged($before, $command->fieldName));

            return true;
        });
        if ($changed) {
            $this->events->dispatch(new MetadataChanged($command->objectName));
        }
    }

    private function assertMayBeRequired(string $objectName, FieldDefinition $field): void
    {
        $name = $field->getName();
        $type = $field->getType();
        if ($this->fieldTypes->isComputed($type)) {
            throw InvalidMetadataDefinition::computedRequired($name);
        }
        // As when a required field is restricted (RestrictFieldHandler).
        if (null !== $field->getRestriction() && null === $this->fieldTypes->defaultValue($type, $field->getSettings() + $this->fieldTypes->defaultSettings($type))) {
            throw InvalidMetadataDefinition::cannotBeRequired($name, new Message('metadata.required.restricted', 'it is restricted and has no default: whoever may create records but not write it could not fill it in. Give it a default first'));
        }
        // Saving such a form is refused (FormDefinitionCompiler): no record could be made with it.
        if ([] !== $forms = $this->usages->formsWithout($objectName, $name)) {
            throw InvalidMetadataDefinition::missingFromForms($name, $forms);
        }
        if ($this->records->someLackAValue($objectName, $name)) {
            throw InvalidMetadataDefinition::cannotBeRequired($name, new Message('metadata.required.empty_records', 'some records have no value in it. Fill them in first'));
        }
    }

    private function assertMayBeUnique(string $objectName, FieldDefinition $field): void
    {
        $name = $field->getName();
        $type = $field->getType();
        if ($this->fieldTypes->isWriteOnly($type)) {
            throw InvalidMetadataDefinition::writeOnlyField($name, FieldUse::Unique);
        }
        if ($field->isManyToMany()) {
            throw InvalidMetadataDefinition::manyToManyField($name, FieldUse::Unique);
        }
        if (!$this->fieldTypes->supportsUnique($type)) {
            throw InvalidMetadataDefinition::notUniqueType($name, $type);
        }
        if ($this->records->someShareAValue($objectName, $name)) {
            throw InvalidMetadataDefinition::cannotBeUnique($name, new Message('metadata.unique.shared_values', 'some records hold the same value, and the values of deleted records count too. Change them first'));
        }
    }
}
