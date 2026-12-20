<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\UI\Api\ObjectJson;
use App\Module\Record\UI\Api\RecordJson;
use App\Shared\Mcp\McpResources;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The objects the caller may read, as resources of the MCP server: what a person may attach to
 * a conversation (metadata-driven://objects/<object>, its description), and a record by its
 * address (metadata-driven://objects/<object>/records/<id>).
 */
#[AutoconfigureTag(McpResources::TAG)]
final readonly class ObjectResources implements McpResources
{
    private const string OBJECTS = self::SCHEME.'objects/';

    public function __construct(
        private ObjectJson $objectJson,
        private McpObjects $objects,
        private RecordJson $recordJson,
    ) {
    }

    public function list(): array
    {
        return array_map(static fn (ObjectDefinitionDto $object): array => [
            'uri' => self::OBJECTS.$object->name,
            'name' => $object->name,
            'title' => $object->labelPlural,
            'description' => \sprintf('The object "%s" and its fields.', $object->labelSingular),
            'mimeType' => 'application/json',
        ], $this->objectJson->readable());
    }

    public function templates(): array
    {
        return [
            ['uriTemplate' => self::OBJECTS.'{object}', 'name' => 'object', 'title' => 'An object', 'description' => 'An object and its fields.', 'mimeType' => 'application/json'],
            ['uriTemplate' => self::OBJECTS.'{object}/records/{id}', 'name' => 'record', 'title' => 'A record', 'description' => 'A record of an object.', 'mimeType' => 'application/json'],
        ];
    }

    public function read(string $uri): ?array
    {
        if (1 !== preg_match('~^'.preg_quote(self::OBJECTS, '~').'([a-z][a-z0-9_]*)(?:/records/([^/]+))?$~', $uri, $m)) {
            return null;
        }
        $object = $this->objects->object($m[1]);
        $data = isset($m[2])
            ? $this->recordJson->one($object, $this->objects->record($object, rawurldecode($m[2])))
            : $this->objectJson->describe($object, $this->objects->writes());

        return ['mimeType' => 'application/json', 'text' => json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)];
    }
}
