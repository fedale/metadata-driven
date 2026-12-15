<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Handler;

use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\ComputedFields;
use App\Module\Metadata\Application\Relation\RelationDependencyChecker;
use App\Module\Metadata\Contract\Dto\ManyToManySettings;
use App\Module\Metadata\Contract\Dto\RelationSettings;
use App\Module\Metadata\Contract\Dto\SystemField;
use App\Module\Metadata\Contract\Event\FieldDefinitionCreated;
use App\Module\Metadata\Contract\Event\MetadataChanged;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Domain\Exception\FieldUse;
use App\Module\Metadata\Domain\Exception\InvalidMetadataDefinition;
use App\Module\Metadata\Domain\Model\MachineName;
use App\Module\Metadata\Domain\Repository\ObjectDefinitionRepository;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Uid\Uuid;

final class CreateFieldHandler
{
    public function __construct(
        private readonly ObjectDefinitionRepository $objects,
        private readonly FieldTypeCatalogInterface $fieldTypes,
        private readonly EventDispatcherInterface $events,
        private readonly TransactionRunner $transactions,
        private readonly MetadataRegistryInterface $metadata,
        private readonly RelationDependencyChecker $dependencies,
        private readonly ComputedFields $computed,
    ) {
    }

    /**
     * A Yes / No field named as a system field takes the system field over (its label and
     * settings): its id is returned, no field is made.
     *
     * @return string the id of the new field definition
     */
    public function __invoke(CreateFieldCommand $command): string
    {
        if (!$this->fieldTypes->supports($command->type)) {
            throw InvalidMetadataDefinition::unknownFieldType($command->type, $this->fieldTypes->names());
        }
        $settings = $this->fieldTypes->resolveSettings($command->type, $command->settings);
        if ($command->isUnique && $this->fieldTypes->isWriteOnly($command->type)) {
            throw InvalidMetadataDefinition::writeOnlyField($command->name, FieldUse::Unique);
        }
        if ($command->isUnique && ManyToManySettings::FIELD_TYPE === $command->type) {
            throw InvalidMetadataDefinition::manyToManyField($command->name, FieldUse::Unique);
        }
        if ($command->isUnique && !$this->fieldTypes->supportsUnique($command->type)) {
            throw InvalidMetadataDefinition::notUniqueType($command->name, $command->type);
        }

        $fieldId = $this->transactions->run(function () use ($command, $settings): string {
            $object = $this->objects->findByName($command->objectName)
                ?? throw ObjectDefinitionNotFound::named($command->objectName);
            $systemField = SystemField::tryFrom($command->name);
            if (null !== $systemField && SystemField::TYPE === $command->type && $object->hasField($systemField->value) && $object->getField($systemField->value)->isSystem()) {
                // The column is there already: nothing for the schema to do. The settings given
                // change the system field's, which stays true by default unless told otherwise.
                $settings = $this->fieldTypes->resolveSettings($command->type, $command->settings + SystemField::settings());
                $field = $object->takeOverSystemField($systemField, $command->label, $command->isRequired, $command->isUnique, $settings);
                $this->objects->save($object);

                return $field->getId()->toRfc4122();
            }
            $this->computed->assertValid($object, $command->name, $command->type, $settings, $command->isRequired);
            if (RelationSettings::FIELD_TYPE === $command->type) {
                $relation = RelationSettings::fromSettings($settings);
                $this->assertTargetIsValid($relation->target, $relation->inverseName);
                $this->dependencies->assertValid($object, $command->name, $relation);
            }
            if (ManyToManySettings::FIELD_TYPE === $command->type) {
                $manyToMany = ManyToManySettings::fromSettings($settings);
                $this->assertTargetIsValid($manyToMany->target, $manyToMany->inverseName);
                $this->assertJunctionIsValid($object->getName(), $command->name, $manyToMany);
            }

            $field = $object->addField(
                Uuid::v7(),
                $command->name,
                $command->type,
                $command->label,
                $command->isRequired,
                $command->isUnique,
                $settings,
            );
            $this->objects->save($object);

            $fieldId = $field->getId()->toRfc4122();
            $this->events->dispatch(new FieldDefinitionCreated(
                $object->getId()->toRfc4122(),
                $object->getName(),
                $fieldId,
                $field->getName(),
            ));

            return $fieldId;
        });
        $this->events->dispatch(new MetadataChanged($command->objectName));

        return $fieldId;
    }

    /**
     * A junction object of its own, active, whose two relation fields point at the object and at
     * the target, and that keeps them unique together (any set holding both: a link is made at
     * most once, as in a link table).
     */
    private function assertJunctionIsValid(string $objectName, string $fieldName, ManyToManySettings $settings): void
    {
        if (!$settings->goesThrough()) {
            return;
        }
        $through = (string) $settings->through;
        if (\in_array($through, [$objectName, $settings->target], true)) {
            throw InvalidMetadataDefinition::invalidJunction($fieldName, new Message('metadata.junction.not_its_own', '"%object%" is the object or the target: a junction object is one of its own', ['object' => $through]));
        }
        $junction = $this->objects->findByName($through);
        if (null === $junction || !$junction->isActive()) {
            throw InvalidMetadataDefinition::invalidJunction($fieldName, new Message('metadata.junction.not_found', 'the junction object "%object%" does not exist', ['object' => $through]));
        }
        foreach ([(string) $settings->throughSource => $objectName, (string) $settings->throughTarget => $settings->target] as $junctionField => $pointsAt) {
            $field = $junction->hasField($junctionField) ? $junction->getField($junctionField) : null;
            if (null === $field || RelationSettings::FIELD_TYPE !== $field->getType() || $field->getTarget() !== $pointsAt) {
                throw InvalidMetadataDefinition::invalidJunction($fieldName, new Message('metadata.junction.not_a_relation', '"%field%" must be a relation field of "%object%" pointing at "%target%"', ['field' => $junctionField, 'object' => $through, 'target' => $pointsAt]));
            }
        }
        if ($settings->throughSource === $settings->throughTarget) {
            throw InvalidMetadataDefinition::invalidJunction($fieldName, new Message('metadata.junction.same_fields', '"throughSource" and "throughTarget" must be two different fields'));
        }
        foreach ($junction->getUniqueTogether() as $set) {
            if (\in_array($settings->throughSource, $set, true) && \in_array($settings->throughTarget, $set, true)) {
                return;
            }
        }
        throw InvalidMetadataDefinition::invalidJunction($fieldName, new Message('metadata.junction.not_unique_together', 'make "%source%" and "%target%" of "%object%" unique together first (metadata:object:unique %object% %source%,%target%)', ['source' => (string) $settings->throughSource, 'target' => (string) $settings->throughTarget, 'object' => $through]));
    }

    /**
     * The target must exist, and the inverse name must be free on it: neither one of its
     * fields nor the inverse side of another relation or many-to-many field pointing at it.
     */
    private function assertTargetIsValid(string $targetName, ?string $inverseName): void
    {
        $target = $this->objects->findByName($targetName)
            ?? throw InvalidMetadataDefinition::unknownRelationTarget($targetName);

        if (null === $inverseName) {
            return;
        }
        MachineName::assert($inverseName);
        $taken = $target->hasField($inverseName);
        foreach ([...$this->metadata->incomingRelations($target->getName()), ...$this->metadata->incomingManyToMany($target->getName())] as $reference) {
            $taken = $taken || $reference->settings->inverseName === $inverseName;
        }
        if ($taken) {
            throw InvalidMetadataDefinition::inverseNameTaken($target->getName(), $inverseName);
        }
    }
}
