<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Handler;

use App\Module\Metadata\Application\Lifecycle\MetadataUsages;
use App\Module\Metadata\Contract\Dto\TranslationKey;
use App\Module\Metadata\Contract\Event\FieldDefinitionPurged;
use App\Module\Metadata\Contract\Event\MetadataChanged;
use App\Module\Metadata\Contract\Event\ObjectDefinitionPurged;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Domain\Exception\InvalidMetadataDefinition;
use App\Module\Metadata\Domain\Repository\ObjectDefinitionRepository;
use App\Module\Metadata\Domain\Repository\TranslationRepository;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Forgets an archived object or field for good, its data with it: the definition, its
 * translations and (through the listeners of the purge events) its table or column and its
 * permissions. Only what is archived can be purged, but by purgeObjects(), for whoever takes away
 * a whole set of objects (a package uninstalled); there is no way back.
 */
final class PurgeHandler
{
    public function __construct(
        private readonly ObjectDefinitionRepository $objects,
        private readonly TranslationRepository $translations,
        private readonly MetadataRegistryInterface $metadata,
        private readonly MetadataUsages $usages,
        private readonly EventDispatcherInterface $events,
        private readonly TransactionRunner $transactions,
    ) {
    }

    /**
     * Refused while a relation or many-to-many field of another object points at it, an
     * archived one included: its foreign key needs the table.
     */
    public function purgeObject(string $objectName): void
    {
        $this->transactions->run(function () use ($objectName): void {
            $object = $this->objects->findByName($objectName);
            $archived = $this->metadata->archivedObjects()[$objectName] ?? null;
            if (null === $object || $object->isActive() || null === $archived) {
                throw InvalidMetadataDefinition::unknownArchivedObject($objectName);
            }
            $usages = $this->pointingAt($objectName, []);
            if ([] !== $usages) {
                throw InvalidMetadataDefinition::objectInUseForPurge($objectName, $usages);
            }

            $this->translations->removeKeysUnder(TranslationKey::objectPrefixes($objectName));
            $this->objects->remove($object);
            $this->events->dispatch(new ObjectDefinitionPurged($archived));
        });
        $this->events->dispatch(new MetadataChanged($objectName));
    }

    /**
     * @param list<string> $objectNames active or archived
     *
     * @return array<string, list<string|Message>> what else uses each, those nothing uses left out
     */
    public function usesOfObjects(array $objectNames): array
    {
        $uses = [];
        foreach ($objectNames as $name) {
            $found = [
                // An archived object is used by nothing active.
                ...$this->metadata->hasObject($name) ? $this->usages->ofObject($name, $objectNames) : [],
                ...$this->pointingAt($name, $objectNames, archivedOnly: true),
            ];
            if ([] !== $found) {
                $uses[$name] = $found;
            }
        }

        return $uses;
    }

    /**
     * Forgets several objects at once, active or archived: nothing else may use them, but they may
     * point at one another, which purging them one by one refuses.
     *
     * @param list<string> $objectNames
     */
    public function purgeObjects(array $objectNames): void
    {
        $this->transactions->run(function () use ($objectNames): void {
            $known = [...$this->metadata->allObjects(), ...$this->metadata->archivedObjects()];
            $definitions = [];
            foreach ($objectNames as $name) {
                $definitions[$name] = $known[$name] ?? throw ObjectDefinitionNotFound::named($name);
                if ($definitions[$name]->isSystem) {
                    throw InvalidMetadataDefinition::systemObjectArchived($name);
                }
            }
            foreach ($this->usesOfObjects($objectNames) as $name => $usages) {
                throw InvalidMetadataDefinition::objectInUseForPurge($name, $usages);
            }
            foreach ($objectNames as $name) {
                $this->translations->removeKeysUnder(TranslationKey::objectPrefixes($name));
                $this->objects->remove($this->objects->findByName($name) ?? throw ObjectDefinitionNotFound::named($name));
            }
            foreach ($definitions as $name => $definition) {
                $this->events->dispatch(new ObjectDefinitionPurged($definition, array_values(array_diff_key($definitions, [$name => true]))));
            }
        });
        foreach ($objectNames as $name) {
            $this->events->dispatch(new MetadataChanged($name));
        }
    }

    public function purgeField(string $objectName, string $fieldName): void
    {
        $this->transactions->run(function () use ($objectName, $fieldName): void {
            $object = $this->objects->findByName($objectName);
            if (null === $object || !$object->isActive()) {
                throw ObjectDefinitionNotFound::named($objectName);
            }
            $before = $this->metadata->getObject($objectName);
            $field = $before->archivedFields[$fieldName] ?? throw InvalidMetadataDefinition::unknownArchivedField($objectName, $fieldName);

            $this->translations->removeKeysUnder(TranslationKey::fieldPrefixes($objectName, $fieldName));
            $object->removeArchivedField($fieldName);
            $this->objects->save($object);
            $this->events->dispatch(new FieldDefinitionPurged($before, $field));
        });
        $this->events->dispatch(new MetadataChanged($objectName));
    }

    /**
     * The relation and many-to-many fields of the other objects whose foreign keys need its table,
     * the archived ones included.
     *
     * @param list<string> $except objects whose fields do not count
     *
     * @return list<Message>
     */
    private function pointingAt(string $objectName, array $except, bool $archivedOnly = false): array
    {
        $usages = [];
        foreach ($this->objects->findAll() as $other) {
            if ($other->getName() === $objectName || \in_array($other->getName(), $except, true)) {
                continue;
            }
            foreach ([...$other->getFields(), ...$other->getArchivedFields()] as $field) {
                $where = ['object' => $other->getName(), 'field' => $field->getName()];
                $isArchived = $field->isArchived() || !$other->isActive();
                if ($archivedOnly && !$isArchived) {
                    continue;
                }
                if ($field->getTarget() === $objectName) {
                    $usages[] = match (true) {
                        $field->isManyToMany() && $isArchived => new Message('metadata.usage.archived_many_to_many_points_at', 'many-to-many field "%object%.%field%" (archived) points at it', $where),
                        $field->isManyToMany() => new Message('metadata.usage.many_to_many_points_at', 'many-to-many field "%object%.%field%" points at it', $where),
                        $isArchived => new Message('metadata.usage.archived_relation_points_at', 'relation field "%object%.%field%" (archived) points at it', $where),
                        default => new Message('metadata.usage.relation_points_at', 'relation field "%object%.%field%" points at it', $where),
                    };
                }
                if ($field->getThrough() === $objectName) {
                    $usages[] = $isArchived
                        ? new Message('metadata.usage.archived_many_to_many_through', 'many-to-many field "%object%.%field%" (archived) goes through it', $where)
                        : new Message('metadata.usage.many_to_many_through', 'many-to-many field "%object%.%field%" goes through it', $where);
                }
            }
        }

        return $usages;
    }
}
