<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\UI\Api\ApiCursor;
use App\Module\Record\UI\Api\RecordJson;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * search_records: a page of an object's records, as the REST API's list (docs/api.md), filtered,
 * searched, sorted, paged by a cursor.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class SearchRecordsTool implements McpTool
{
    public const int MAX_LIMIT = 50;

    public function __construct(
        private McpObjects $objects,
        private RecordFinderInterface $finder,
        private RecordJson $json,
        private ApiCursor $cursors,
    ) {
    }

    public function name(): string
    {
        return 'search_records';
    }

    public function title(): string
    {
        return 'Search records';
    }

    public function description(): string
    {
        return 'Searches the records of an object: by text (as the search box of its list), by filters on its fields (all must hold), sorted by a field. Gives a page of records with their values (only the fields you may read), the total count, and a cursor for the next page (null on the last). '
            .'Operators: eq, neq, lt, lte, gt, gte, contains, not_contains, starts_with, ends_with (one value); in (a list); between (two values); empty, not_empty (no value). '
            .'Values as the fields keep them: a select\'s key, a date YYYY-MM-DD, a relation\'s record id.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64],
                'query' => ['type' => 'string', 'description' => 'Text to search for, as in the search box.', 'maxLength' => 200],
                'filters' => [
                    'type' => 'array',
                    'maxItems' => 20,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'field' => ['type' => 'string', 'description' => 'A field\'s name, or "id".'],
                            'operator' => ['type' => 'string', 'enum' => RecordFilter::OPERATORS],
                            'value' => ['description' => 'A string or a number; a list for in, two for between; nothing for empty and not_empty.'],
                        ],
                        'required' => ['field', 'operator'],
                        'additionalProperties' => false,
                    ],
                ],
                'sort' => ['type' => 'string', 'description' => 'A field to sort on, "-" in front for descending (e.g. "-amount"). Oldest record first without; the creation date is no field to sort on.', 'maxLength' => 65],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Records a page, 20 by default.'],
                'cursor' => ['type' => 'string', 'description' => 'The "next" of the page before, with the same object, filters and sort.', 'maxLength' => 500],
            ],
            'required' => ['object'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $object = $this->objects->object(McpObjects::text($arguments['object']));
        $sort = isset($arguments['sort']) ? McpObjects::text($arguments['sort']) : null;
        if (null !== $sort && 1 !== preg_match('/^-?[a-z][a-z0-9_]*$/', $sort)) {
            throw new McpToolFailed('sort: a field\'s name, "-" in front for descending.');
        }
        $limit = \is_int($arguments['limit'] ?? null) ? $arguments['limit'] : 20;
        try {
            $after = isset($arguments['cursor']) ? $this->cursors->decode(McpObjects::text($arguments['cursor']), $object->name, $sort) : null;
            // One more than the page: whether there is a next one.
            $result = $this->finder->search($object->name, self::filters($arguments['filters'] ?? []), null === $sort ? null : ltrim($sort, '-'), str_starts_with($sort ?? '', '-'), $limit + 1, $after, isset($arguments['query']) ? McpObjects::text($arguments['query']) : null);
        } catch (InvalidRecordSearch $e) {
            throw new McpToolFailed($e->getMessage(), 0, $e);
        } catch (HttpExceptionInterface $e) {
            throw new McpToolFailed($e->getMessage(), 0, $e);
        }
        $records = \array_slice($result->records, 0, $limit);
        $last = end($records);

        return [
            'records' => $this->json->many($object, $records),
            'total' => $result->total,
            'next' => \count($result->records) > $limit && false !== $last ? $this->cursors->encode($object->name, $last->id, $sort) : null,
        ];
    }

    /**
     * @return list<RecordFilter>
     */
    private static function filters(mixed $filters): array
    {
        $tests = [];
        foreach (\is_array($filters) ? $filters : [] as $filter) {
            if (!\is_array($filter)) {
                continue;
            }
            $value = $filter['value'] ?? null;
            $tests[] = new RecordFilter(McpObjects::text($filter['field']), McpObjects::text($filter['operator']), match (true) {
                \is_array($value) => array_map(self::scalar(...), array_values($value)),
                null === $value => null,
                default => self::scalar($value),
            });
        }

        return $tests;
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            \is_bool($value) => $value ? '1' : '0',
            \is_scalar($value) => (string) $value,
            default => throw new McpToolFailed('filters: a value is a string, a number or a list of them.'),
        };
    }
}
