<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\CascadeTargets;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a write of the REST API or of the MCP server needs the caller to hold, beyond what the
 * record pipeline checks: the action on the object, delete on whatever a delete cascades to, and
 * the junction's permissions for the rows of a many-to-many through it.
 */
final readonly class ApiWriteAccess
{
    public function __construct(
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private CascadeTargets $cascadeTargets,
    ) {
    }

    /**
     * The object, if it exists (404) and the caller may do $action on its records (403).
     */
    public function objectFor(string $name, RecordAction $action): ObjectDefinitionDto
    {
        try {
            $object = $this->metadata->getObject($name);
        } catch (ObjectDefinitionNotFound $e) {
            throw new NotFoundHttpException(\sprintf('No object "%s".', $name), $e);
        }
        if (!$this->access->canRecords($object->name, $action)) {
            throw new AccessDeniedHttpException(\sprintf('This key may not %s the records of "%s".', $action->value, $object->name));
        }

        return $object;
    }

    /**
     * A cascade deletes records of other objects: it needs their delete permission too.
     */
    public function assertDeletable(ObjectDefinitionDto $object): void
    {
        foreach ($this->cascadeTargets->of($object->name) as $target) {
            if (!$this->access->canRecords($target->name, RecordAction::Delete)) {
                throw new AccessDeniedHttpException(\sprintf('Deleting a "%s" deletes records of "%s" too, which this key may not delete.', $object->name, $target->name));
            }
        }
    }

    /**
     * The rows of a field going through a junction object are records of the junction: given,
     * they need its read, create, update and delete permissions, and delete on whatever deleting
     * a row cascades to (the rule of the page's form, RecordFormFactory::junctionAccess()).
     *
     * @param array<string, mixed> $values
     */
    public function assertRowsWritable(ObjectDefinitionDto $object, array $values): void
    {
        foreach (array_keys($values) as $name) {
            $through = $object->hasField($name) ? $object->field($name)->manyToMany()?->through : null;
            if (null === $through) {
                continue;
            }
            $needed = [$through => RecordAction::data()];
            foreach (array_keys($this->cascadeTargets->of($through)) as $target) {
                $needed[$target] = [RecordAction::Delete];
            }
            foreach ($needed as $junction => $actions) {
                foreach ($actions as $action) {
                    if (!$this->access->canRecords($junction, $action)) {
                        throw new AccessDeniedHttpException(\sprintf('The rows of "%s" are records of "%s": this key may not %s those of "%s".', $name, $through, $action->value, $junction));
                    }
                }
            }
        }
    }
}
