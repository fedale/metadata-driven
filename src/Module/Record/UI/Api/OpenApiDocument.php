<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\Dto\ColumnType;
use App\Module\FieldType\Contract\Dto\StatusMachine;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\CascadeTargets;
use App\Module\Record\Application\FieldAccess;
use App\Shared\Api\ApiCaller;
use App\Shared\Api\OpenApiPathsInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The REST API described as OpenAPI 3.1 (docs/api.md, "OpenAPI"), for the key asking: the
 * objects its role may read, each with the operations it may do on their records, and of each
 * record the fields it may read (and, for writing, write). Generated from the model on each
 * request: a field added is there at once.
 */
final readonly class OpenApiDocument
{
    private const string PROBLEM = '#/components/responses/Problem';

    public function __construct(
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private FieldAccess $fields,
        private FieldTypeRegistryInterface $fieldTypes,
        private UrlGeneratorInterface $urls,
        private CascadeTargets $cascadeTargets,
        /** @var iterable<OpenApiPathsInterface> the other modules' endpoints */
        #[AutowireIterator('app.openapi_paths')]
        private iterable $others,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(ApiCaller $caller): array
    {
        // A personal token of the read scope writes nothing; an application given the messages
        // alone doesn't read the records either.
        $writes = $caller->writes();
        $paths = self::commonPaths();
        if (!$caller->reads()) {
            $paths = array_intersect_key($paths, ['/me' => true, '/openapi.json' => true]);
        }
        $schemas = self::commonSchemas();
        foreach ($caller->reads() ? $this->metadata->allObjects() : [] as $object) {
            if (!$this->access->canRecords($object->name, RecordAction::Read)) {
                continue;
            }
            $schemas[$object->name.'.Record'] = $this->recordSchema($object);
            $may = [];
            foreach ([RecordAction::Create, RecordAction::Update, RecordAction::Delete] as $action) {
                $may[$action->value] = $writes && $this->access->canRecords($object->name, $action);
            }
            if ($may['create'] || $may['update']) {
                $schemas[$object->name.'.Values'] = $this->valuesSchema($object);
            }
            foreach ($this->objectPaths($object, $may) as $path => $operations) {
                $paths[$path] = $operations;
            }
        }

        foreach ($this->others as $other) {
            $paths = [...$paths, ...$other->paths($caller)];
            $schemas = [...$schemas, ...$other->schemas($caller)];
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Records API',
                'version' => '1',
                'description' => 'The workspace\'s records, as this key\'s role may read and write them. Generated for the key: another role sees other objects, operations and fields.',
            ],
            'servers' => [['url' => \dirname($this->urls->generate('api_openapi', [], UrlGeneratorInterface::ABSOLUTE_URL))]],
            'security' => [['apiKey' => []]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => ['apiKey' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'An API key, md_<prefix>_<secret>, made in Admin > API keys.']],
                'schemas' => $schemas,
                'responses' => [
                    'Problem' => [
                        'description' => 'A problem (RFC 9457): 400 a request the API can\'t take, 401 no valid key, 403 not for this key, 404 not there, 409 a conflict, 415 a body of another type, 422 a record not valid, 429 too many requests.',
                        'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, bool> $may the key's rights on the object's records, by action
     *
     * @return array<string, array<string, mixed>>
     */
    private function objectPaths(ObjectDefinitionDto $object, array $may): array
    {
        $base = '/objects/'.$object->name.'/records';
        $record = ['$ref' => '#/components/schemas/'.$object->name.'.Record'];
        $id = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => self::keySchema($object->keyType)];
        $tag = [$object->name];

        $collection = ['get' => [
            'tags' => $tag,
            'operationId' => $object->name.'.list',
            'summary' => \sprintf('A page of %s', $object->labelPlural),
            'parameters' => [
                ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RecordListQuery::MAX_LIMIT, 'default' => 50]],
                ['name' => 'after', 'in' => 'query', 'description' => 'The cursor of the page before: its meta.next.', 'schema' => ['type' => 'string']],
                ['name' => 'sort', 'in' => 'query', 'description' => 'A field to sort on, "-" in front going down.', 'schema' => ['type' => 'string', 'pattern' => '^-?[a-z][a-z0-9_]*$']],
                ['name' => 'q', 'in' => 'query', 'description' => 'The object\'s search.', 'schema' => ['type' => 'string', 'maxLength' => 200]],
                ['name' => 'filter', 'in' => 'query', 'style' => 'deepObject', 'explode' => true, 'description' => 'filter[<field>][<operator>]=<value>; docs/api.md lists the operators.', 'schema' => ['type' => 'object', 'additionalProperties' => true]],
            ],
            'responses' => [
                '200' => self::json('The page', ['type' => 'object', 'properties' => [
                    'data' => ['type' => 'array', 'items' => $record],
                    'meta' => ['type' => 'object', 'properties' => ['total' => ['type' => 'integer'], 'next' => ['type' => ['string', 'null']]]],
                ]]),
                'default' => ['$ref' => self::PROBLEM],
            ],
        ]];
        $one = [
            'parameters' => [$id],
            'get' => ['tags' => $tag, 'operationId' => $object->name.'.show', 'summary' => \sprintf('A %s', $object->labelSingular), 'responses' => ['200' => self::json('The record', $record), 'default' => ['$ref' => self::PROBLEM]]],
        ];
        $paths = [];
        if ($may['create']) {
            $collection['post'] = [
                'tags' => $tag,
                'operationId' => $object->name.'.create',
                'summary' => \sprintf('Create a %s', $object->labelSingular),
                'requestBody' => $this->body($object),
                'responses' => ['201' => self::json('The record created; Location is its URL', $record), 'default' => ['$ref' => self::PROBLEM]],
            ];
        }
        if ($may['update']) {
            $one['patch'] = [
                'tags' => $tag,
                'operationId' => $object->name.'.update',
                'summary' => \sprintf('Change a %s: the values given only', $object->labelSingular),
                'requestBody' => $this->body($object),
                'responses' => ['200' => self::json('The record changed', $record), 'default' => ['$ref' => self::PROBLEM]],
            ];
            $transitions = $this->transitions($object);
            if ([] !== $transitions) {
                $paths[$base.'/{id}/transitions/{field}/{name}'] = [
                    'parameters' => [
                        $id,
                        ['name' => 'field', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => array_keys($transitions)]],
                        ['name' => 'name', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => array_values(array_unique(array_merge(...array_values($transitions))))]],
                    ],
                    'post' => [
                        'tags' => $tag,
                        'operationId' => $object->name.'.transition',
                        'summary' => 'Take a transition of a status',
                        'responses' => ['200' => self::json('The record, the transition taken', $record), 'default' => ['$ref' => self::PROBLEM]],
                    ],
                ];
            }
        }
        if ($may['delete']) {
            $one['delete'] = ['tags' => $tag, 'operationId' => $object->name.'.delete', 'summary' => \sprintf('Delete a %s', $object->labelSingular), 'responses' => ['204' => ['description' => 'Deleted'], 'default' => ['$ref' => self::PROBLEM]]];
        }
        $paths[$base] = $collection;
        $paths[$base.'/{id}'] = $one;
        $paths[$base.'/{id}/history'] = [
            'parameters' => [$id],
            'get' => [
                'tags' => $tag,
                'operationId' => $object->name.'.history',
                'summary' => 'The record\'s history, the latest first',
                'parameters' => [
                    ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RecordApiController::HISTORY_MAX_LIMIT, 'default' => 20]],
                    ['name' => 'offset', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 0, 'default' => 0]],
                ],
                'responses' => [
                    '200' => self::json('A page of the history', ['type' => 'object', 'properties' => [
                        'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/HistoryEntry']],
                        'meta' => ['type' => 'object', 'properties' => ['next' => ['type' => ['integer', 'null']]]],
                    ]]),
                    'default' => ['$ref' => self::PROBLEM],
                ],
            ],
        ];
        ksort($paths);

        return $paths;
    }

    /**
     * The status fields the key may write, each with its transitions' names.
     *
     * @return array<string, list<string>>
     */
    private function transitions(ObjectDefinitionDto $object): array
    {
        $transitions = [];
        foreach ($object->fields as $field) {
            if ('status' === $field->type && $this->fields->canWrite($object, $field)) {
                $names = array_keys(StatusMachine::fromSettings($field->settings)->transitions);
                if ([] !== $names) {
                    $transitions[$field->name] = array_map(strval(...), $names);
                }
            }
        }

        return $transitions;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(ObjectDefinitionDto $object): array
    {
        $values = ['$ref' => '#/components/schemas/'.$object->name.'.Values'];

        return [
            'required' => true,
            'content' => [
                'application/json' => ['schema' => ['type' => 'object', 'required' => ['values'], 'properties' => ['values' => $values]]],
                'multipart/form-data' => [
                    'schema' => ['type' => 'object', 'properties' => [
                        'values' => ['type' => 'string', 'contentMediaType' => 'application/json', 'description' => 'The values, as JSON.'],
                        'files' => ['type' => 'object', 'description' => 'files[<field>] a file, files[<field>][] several: for a field taking several, after the ones it holds (or its value lists).', 'additionalProperties' => true],
                    ]],
                    'encoding' => ['values' => ['contentType' => 'application/json']],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordSchema(ObjectDefinitionDto $object): array
    {
        $values = [];
        foreach ($object->fields as $field) {
            if (!$this->fieldTypes->get($field->type)->isWriteOnly() && $this->fields->canRead($object, $field)) {
                $values[$field->name] = $this->valueSchema($field, false);
            }
        }

        return [
            'type' => 'object',
            'title' => $object->labelSingular,
            'properties' => [
                'id' => self::keySchema($object->keyType),
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                'updatedAt' => ['type' => 'string', 'format' => 'date-time'],
                'values' => ['type' => 'object', 'properties' => (object) $values],
                'rows' => ['type' => 'object', 'description' => 'The rows of the fields going through a junction object the key may read, by field.', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'object']]],
            ],
            'required' => ['id', 'createdAt', 'updatedAt', 'values'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function valuesSchema(ObjectDefinitionDto $object): array
    {
        $values = [];
        foreach ($object->fields as $field) {
            if (!$field->isComputed() && $this->fields->canWrite($object, $field) && $this->writesRows($field)) {
                $values[$field->name] = $this->valueSchema($field, true) + ($field->isRequired ? ['description' => 'Required.'] : []);
            }
        }

        return ['type' => 'object', 'title' => $object->labelSingular.' values', 'properties' => (object) $values, 'additionalProperties' => false];
    }

    /**
     * Whether the key may write the field's rows, for a field going through a junction object:
     * the rule of RecordWriteApiController::assertRowsWritable(). Any other field: yes.
     */
    private function writesRows(FieldDefinitionDto $field): bool
    {
        $through = $field->manyToMany()?->through;
        if (null === $through) {
            return true;
        }
        foreach (RecordAction::data() as $action) {
            if (!$this->access->canRecords($through, $action)) {
                return false;
            }
        }
        foreach (array_keys($this->cascadeTargets->of($through)) as $target) {
            if (!$this->access->canRecords($target, RecordAction::Delete)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A field's value, as RecordJson writes it (and the API takes it, as the CSV import does).
     *
     * @return array<string, mixed>
     */
    private function valueSchema(FieldDefinitionDto $field, bool $forWrite): array
    {
        $schema = $this->baseSchema($field, $forWrite);
        $schema['title'] = $field->label;

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseSchema(FieldDefinitionDto $field, bool $forWrite): array
    {
        if ('file' === $field->type) {
            $one = $forWrite ? ['type' => 'string', 'description' => 'The id of a file the record holds, to keep; a new one is sent as files[<field>].'] : ['$ref' => '#/components/schemas/File'];

            return null === $field->fileList() ? self::nullable($one) : ['type' => 'array', 'items' => $one];
        }
        $target = $field->target();
        if (null !== $target) {
            $key = self::keySchema($this->keyTypeOf($target));
            $manyToMany = $field->manyToMany();
            if (null === $manyToMany) {
                return self::nullable($key);
            }
            if ($manyToMany->goesThrough()) {
                return ['type' => 'array', 'description' => 'Rows of the junction object '.$manyToMany->through.'.'];
            }

            return ['type' => 'array', 'items' => $key];
        }
        $options = match ($field->type) {
            'select' => $field->settings['options'] ?? [],
            'status' => $field->settings['states'] ?? [],
            default => null,
        };
        if (\is_array($options)) {
            $values = array_values(array_filter(array_map(static fn (mixed $option): mixed => \is_array($option) ? ($option['value'] ?? null) : null, $options), \is_string(...)));

            return ['type' => ['string', 'null'], 'enum' => [...$values, null]];
        }
        if ('tags' === $field->type) {
            return ['type' => 'array', 'items' => ['type' => 'string']];
        }
        try {
            $column = $this->fieldTypes->get($field->type)->columnSpec($field->settings)->type;
        } catch (\Throwable) {
            return [];
        }

        return match ($column) {
            ColumnType::Integer => ['type' => ['integer', 'null']],
            ColumnType::Decimal => $forWrite ? ['type' => ['string', 'number', 'null']] : ['type' => ['string', 'null'], 'description' => 'A decimal, as a string not to lose a digit.'],
            ColumnType::Boolean => ['type' => ['boolean', 'null']],
            ColumnType::Date => ['type' => ['string', 'null'], 'format' => 'date'],
            ColumnType::DateTime => ['type' => ['string', 'null'], 'format' => 'date-time'],
            ColumnType::Time => ['type' => ['string', 'null'], 'pattern' => '^\d\d:\d\d(:\d\d)?$'],
            ColumnType::Json => [],
            default => ['type' => ['string', 'null']],
        };
    }

    private function keyTypeOf(string $object): KeyType
    {
        try {
            return $this->metadata->getObject($object)->keyType;
        } catch (ObjectDefinitionNotFound) {
            return KeyType::Uuid;
        }
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function nullable(array $schema): array
    {
        return ['anyOf' => [$schema, ['type' => 'null']]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function keySchema(KeyType $type): array
    {
        return KeyType::Integer === $type ? ['type' => 'string', 'pattern' => '^\d+$'] : ['type' => 'string', 'format' => 'uuid'];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function json(string $description, array $schema): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => $schema]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function commonSchemas(): array
    {
        return [
            'Problem' => ['type' => 'object', 'properties' => [
                'type' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'status' => ['type' => 'integer'],
                'detail' => ['type' => 'string'],
                'errors' => ['type' => 'object', 'description' => 'What was refused, by field or parameter ("_record" for the record as a whole).', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ]],
            'File' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'name' => ['type' => 'string'],
                'size' => ['type' => 'integer'],
                'type' => ['type' => 'string'],
                'url' => ['type' => 'string', 'format' => 'uri'],
            ]],
            'HistoryEntry' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'string'],
                'action' => ['type' => 'string', 'enum' => ['create', 'update', 'delete', 'restore']],
                'at' => ['type' => 'string', 'format' => 'date-time'],
                'actor' => ['type' => ['string', 'null']],
                'actorLabel' => ['type' => ['string', 'null'], 'description' => 'Who made the change, by name: a portal user by their record.'],
                'path' => ['type' => 'string'],
                'pathLabel' => ['type' => ['string', 'null']],
                'changes' => ['type' => 'array', 'items' => ['type' => 'object']],
            ]],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function commonPaths(): array
    {
        $problem = ['$ref' => self::PROBLEM];

        return [
            '/me' => ['get' => ['operationId' => 'me', 'summary' => 'The key, its role and workspace', 'responses' => ['200' => self::json('The key', ['type' => 'object']), 'default' => $problem]]],
            '/objects' => ['get' => ['operationId' => 'objects', 'summary' => 'The objects the key may read', 'responses' => ['200' => self::json('The objects', ['type' => 'object']), 'default' => $problem]]],
            '/objects/{object}' => [
                'parameters' => [['name' => 'object', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                'get' => ['operationId' => 'object', 'summary' => 'An object and the fields the key may read', 'responses' => ['200' => self::json('The object', ['type' => 'object']), 'default' => $problem]],
            ],
            '/files/{id}' => [
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']]],
                'get' => ['operationId' => 'file', 'summary' => 'A file\'s bytes', 'responses' => ['200' => ['description' => 'The file', 'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream']]]], 'default' => $problem]],
            ],
            '/openapi.json' => ['get' => ['operationId' => 'openapi', 'summary' => 'This document', 'responses' => ['200' => self::json('OpenAPI 3.1', ['type' => 'object']), 'default' => $problem]]],
        ];
    }
}
