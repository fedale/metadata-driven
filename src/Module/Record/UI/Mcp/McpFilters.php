<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Record\Contract\Dto\RecordFilter;
use App\Shared\Mcp\McpToolFailed;

/**
 * The filters of the tools that search the records of an object: how they are described, and as
 * the search takes them.
 */
final class McpFilters
{
    public const string FORMAT = 'Operators: eq, neq, lt, lte, gt, gte, contains, not_contains, starts_with, ends_with (one value); in (a list); between (two values); empty, not_empty (no value). '
        .'Values as the fields keep them: a select\'s key, a date YYYY-MM-DD, a relation\'s record id.';

    public const array SCHEMA = [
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
    ];

    /**
     * @return list<RecordFilter>
     */
    public static function of(mixed $filters): array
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
