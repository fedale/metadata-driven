<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\FieldAccess;
use App\Shared\Api\ApiCaller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The workspace's model as the REST API's caller may see it (docs/api.md, "The model"): the
 * objects whose records it may read, and of each the fields it may read (a password, never
 * read, is listed as write-only).
 */
final class ObjectApiController extends AbstractController
{
    public const string OBJECT_REQUIREMENT = '[a-z][a-z0-9_]*';

    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly AccessCheckerInterface $access,
        private readonly FieldAccess $fields,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly ReadableApiObject $objects,
        private readonly OpenApiDocument $openApi,
    ) {
    }

    /**
     * The API as OpenAPI 3.1, for this key: what its role may read and write (docs/api.md,
     * "OpenAPI").
     */
    #[Route('/api/v1/openapi.json', name: 'api_openapi', methods: ['GET'])]
    public function openApi(): JsonResponse
    {
        return $this->json($this->openApi->build($this->writes()));
    }

    #[Route('/api/v1/objects', name: 'api_objects', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $objects = array_filter($this->metadata->allObjects(), fn (ObjectDefinitionDto $object): bool => $this->access->canRecords($object->name, RecordAction::Read));

        return $this->json(['data' => array_values(array_map(self::summary(...), $objects))]);
    }

    #[Route('/api/v1/objects/{object}', name: 'api_object', requirements: ['object' => self::OBJECT_REQUIREMENT], methods: ['GET'])]
    public function show(string $object): JsonResponse
    {
        $definition = $this->objects->get($object);
        $fields = [];
        // Writing a field: writing records, and the field's own restriction.
        $writes = $this->writes() && ($this->access->canRecords($definition->name, RecordAction::Create) || $this->access->canRecords($definition->name, RecordAction::Update));
        foreach ($definition->fields as $field) {
            $writeOnly = $this->fieldTypes->get($field->type)->isWriteOnly();
            if ($writeOnly || $this->fields->canRead($definition, $field)) {
                $fields[] = $this->field($definition, $field, $writeOnly, $writes);
            }
        }

        return $this->json(self::summary($definition) + ['fields' => $fields]);
    }

    /**
     * Whether the caller may write at all: a personal token of the read scope may not.
     */
    private function writes(): bool
    {
        $caller = $this->getUser();

        return !$caller instanceof ApiCaller || $caller->writes();
    }

    /**
     * @return array<string, mixed>
     */
    private static function summary(ObjectDefinitionDto $object): array
    {
        return [
            'name' => $object->name,
            'label' => $object->labelSingular,
            'labelPlural' => $object->labelPlural,
            'keyType' => $object->keyType->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function field(ObjectDefinitionDto $object, FieldDefinitionDto $field, bool $writeOnly, bool $writes): array
    {
        return [
            'name' => $field->name,
            'label' => $field->label,
            'type' => $field->type,
            'required' => $field->isRequired,
            'unique' => $field->isUnique,
            'computed' => $field->isComputed(),
            'writeOnly' => $writeOnly,
            'writable' => $writes && !$field->isComputed() && $this->fields->canWrite($object, $field),
            'target' => $field->target(),
            'settings' => $field->settings,
        ];
    }
}
