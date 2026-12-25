<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\ManyToManyReference;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\RelationReference;
use App\Module\Metadata\Contract\Exception\FormDefinitionNotFound;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\FieldAccessInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The model as far as whoever is signed in may read it: the objects whose records they may read,
 * with the fields they may read, their labels in their language. The rest is not there, as if it
 * did not exist: what the editor of a member's own dashboards offers and checks against.
 *
 * A relation with an object that is not there is not there either. There are no forms, which are
 * the administrators' matter, and nothing archived. Nothing is kept: the rights are asked each time.
 */
final readonly class ReadableMetadata implements MetadataRegistryInterface
{
    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private FieldAccessInterface $fields,
    ) {
    }

    public function getObject(string $name): ObjectDefinitionDto
    {
        return $this->hasObject($name) ? $this->readable($this->metadata->getObject($name)) : throw ObjectDefinitionNotFound::named($name);
    }

    public function hasObject(string $name): bool
    {
        return $this->metadata->hasObject($name) && $this->access->canRecords($name, RecordAction::Read);
    }

    public function allObjects(): array
    {
        $objects = [];
        foreach ($this->metadata->allObjects() as $name => $object) {
            if ($this->hasObject($name)) {
                $objects[$name] = $this->readable($object);
            }
        }

        return $objects;
    }

    public function archivedObjects(): array
    {
        return [];
    }

    public function incomingRelations(string $targetName): array
    {
        return array_values(array_filter(
            $this->hasObject($targetName) ? $this->metadata->incomingRelations($targetName) : [],
            fn (RelationReference $reference): bool => $this->isReadable($reference->object, $reference->field),
        ));
    }

    public function incomingManyToMany(string $targetName): array
    {
        return array_values(array_filter(
            $this->hasObject($targetName) ? $this->metadata->incomingManyToMany($targetName) : [],
            fn (ManyToManyReference $reference): bool => $this->isReadable($reference->object, $reference->field),
        ));
    }

    public function getForm(string $name): FormDefinitionDto
    {
        throw FormDefinitionNotFound::named($name);
    }

    public function hasForm(string $name): bool
    {
        return false;
    }

    public function allForms(): array
    {
        return [];
    }

    private function readable(ObjectDefinitionDto $object): ObjectDefinitionDto
    {
        return $object->withFields(array_filter($object->fields, fn (FieldDefinitionDto $field): bool => $this->isReadable($object, $field)));
    }

    private function isReadable(ObjectDefinitionDto $object, FieldDefinitionDto $field): bool
    {
        $target = $field->relation()->target ?? $field->manyToMany()?->target;

        return $this->hasObject($object->name)
            && $this->fields->canRead($object, $field)
            && (null === $target || $this->hasObject($target));
    }
}
