<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The object an API request names, if its caller may read its records: a 404 for no such
 * object, a 403 for one it may not read (as the pages answer).
 */
final readonly class ReadableApiObject
{
    public function __construct(
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
    ) {
    }

    public function get(string $name): ObjectDefinitionDto
    {
        try {
            $object = $this->metadata->getObject($name);
        } catch (ObjectDefinitionNotFound $e) {
            throw new NotFoundHttpException(\sprintf('No object "%s".', $name), $e);
        }
        if (!$this->access->canRecords($object->name, RecordAction::Read)) {
            throw new AccessDeniedHttpException(\sprintf('This key may not read the records of "%s".', $object->name));
        }

        return $object;
    }
}
