<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Contract\Dto\RecordGroup;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordMeasure;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * aggregate_records: how many records, their sums and the like, by the values of a field if
 * asked. Of the records and the fields the caller may read, as search_records.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class AggregateRecordsTool implements McpTool
{
    public const int MAX_GROUPS = 100;

    private const int MAX_MEASURES = 10;

    public function __construct(
        private McpObjects $objects,
        private RecordFinderInterface $finder,
        private McpRecordJson $json,
        private FormatsInterface $formats,
    ) {
    }

    public function name(): string
    {
        return 'aggregate_records';
    }

    public function title(): string
    {
        return 'Count and sum records';
    }

    public function description(): string
    {
        return 'Counts the records of an object, and gives the sum, average, least or greatest of its fields, in all and for each value of a field (group_by): use it instead of adding up the pages of search_records. '
            .'Only the records and fields you may read count. sum and avg take number fields, min and max also dates; records without a value are left out of them. '
            .'group_by takes a select, a status, a yes/no, a relation (its id, and the name of the record in "label"), a date (by period) or any other field with one value; not a many-to-many, a rollup, tags or a file. '
            .'"total" is over all the records; "groups" holds the first ones, and "more" says whether there are others. '
            .McpFilters::FORMAT;
    }

    public function inputSchema(): array
    {
        $fields = static fn (string $what): array => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 64], 'maxItems' => self::MAX_MEASURES, 'description' => $what];

        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64],
                'sum' => $fields('Number fields to add up.'),
                'avg' => $fields('Number fields to average.'),
                'min' => $fields('Number or date fields: the least value.'),
                'max' => $fields('Number or date fields: the greatest value.'),
                'group_by' => ['type' => 'string', 'description' => 'A field: a group for each of its values, null for the records without one.', 'maxLength' => 64],
                'period' => ['type' => 'string', 'enum' => array_keys(RecordGrouping::PERIODS), 'description' => 'For group_by on a date: month by default.'],
                'query' => ['type' => 'string', 'description' => 'Text to search for, as in the search box.', 'maxLength' => 200],
                'filters' => McpFilters::SCHEMA,
                'sort' => ['type' => 'string', 'description' => 'The order of the groups, "-" in front for descending: group (its value), count, or a value asked, as sum.amount. By default the largest count first, dates in their order.', 'maxLength' => 70],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_GROUPS, 'description' => 'Groups given, 50 by default.'],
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
        $measures = [];
        foreach (RecordMeasure::FUNCTIONS as $function) {
            foreach (\is_array($arguments[$function] ?? null) ? $arguments[$function] : [] as $field) {
                $measure = new RecordMeasure($function, McpObjects::text($field));
                $measures[$measure->key()] = $measure;
            }
        }
        if (\count($measures) > self::MAX_MEASURES) {
            throw new McpToolFailed(\sprintf('At most %d values (sum, avg, min and max together).', self::MAX_MEASURES));
        }
        $grouping = $this->grouping($object, $arguments, array_keys($measures));
        try {
            $result = $this->finder->aggregate($object->name, McpFilters::of($arguments['filters'] ?? []), array_values($measures), $grouping, isset($arguments['query']) ? McpObjects::text($arguments['query']) : null);
        } catch (InvalidRecordSearch $e) {
            throw new McpToolFailed($e->getMessage(), 0, $e);
        }

        $answer = ['total' => self::group($result->total, $measures)];
        if (null !== $grouping) {
            $field = $object->field($grouping->field);
            $labels = $this->labels($field, array_map(static fn (RecordGroup $group): string|int|bool|null => $group->value, $result->groups));
            $answer['groups'] = array_map(static fn (RecordGroup $group): array => ['group' => $group->value]
                + (\is_string($group->value) && isset($labels[$group->value]) ? ['label' => $labels[$group->value]] : [])
                + self::group($group, $measures), $result->groups);
            $answer['more'] = $result->more;
            if ('date' === $field->type && true === ($field->settings['includeTime'] ?? false)) {
                // Whose midnight ends a day.
                $answer['timezone'] = $grouping->timezone;
            }
        }

        return $answer;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $measures  their keys
     */
    private function grouping(ObjectDefinitionDto $object, array $arguments, array $measures): ?RecordGrouping
    {
        if (!isset($arguments['group_by'])) {
            foreach (['period', 'sort', 'limit'] as $name) {
                if (isset($arguments[$name])) {
                    throw new McpToolFailed(\sprintf('%s: only with group_by.', $name));
                }
            }

            return null;
        }
        $name = McpObjects::text($arguments['group_by']);
        $field = $object->fields[$name] ?? throw new McpToolFailed(\sprintf('Object "%s" has no field "%s" to group by.', $object->name, $name));
        $period = isset($arguments['period']) ? McpObjects::text($arguments['period']) : null;
        // A formula may give a date too.
        if (null === $period && ('date' === $field->type || ('formula' === $field->type && 'date' === ($field->settings['returns'] ?? null)))) {
            $period = 'month';
        }
        $sort = isset($arguments['sort']) ? McpObjects::text($arguments['sort']) : (null === $period ? '-'.RecordGrouping::BY_COUNT : RecordGrouping::BY_GROUP);
        $by = str_starts_with($sort, '-') ? substr($sort, 1) : $sort;
        $known = [RecordGrouping::BY_GROUP, RecordGrouping::BY_COUNT, ...$measures];
        if (!\in_array($by, $known, true)) {
            throw new McpToolFailed(\sprintf('sort: one of %s, "-" in front for descending.', implode(', ', $known)));
        }

        return new RecordGrouping($name, $period, $this->formats->current()->zone()->getName(), $by, str_starts_with($sort, '-'), \is_int($arguments['limit'] ?? null) ? $arguments['limit'] : 50);
    }

    /**
     * @param array<string, RecordMeasure> $measures
     *
     * @return array<string, mixed>
     */
    private static function group(RecordGroup $group, array $measures): array
    {
        $values = [];
        foreach ($measures as $key => $measure) {
            $values[$measure->function][$measure->field] = $group->values[$key] ?? null;
        }

        return ['count' => $group->count] + $values;
    }

    /**
     * What the values are called: an option's or a state's label, a related record's name.
     *
     * @param list<string|int|bool|null> $values
     *
     * @return array<string, string>
     */
    private function labels(FieldDefinitionDto $field, array $values): array
    {
        $target = $field->relation()?->target;
        if (null !== $target) {
            return $this->json->namesOf($target, array_values(array_filter($values, is_string(...))));
        }
        $options = $field->settings[match ($field->type) {
            'select' => 'options',
            'status' => 'states',
            default => '',
        }] ?? null;
        $labels = [];
        foreach (\is_array($options) ? $options : [] as $option) {
            if (\is_array($option) && \is_string($option['value'] ?? null) && \is_string($option['label'] ?? null)) {
                $labels[$option['value']] = $option['label'];
            }
        }

        return $labels;
    }
}
