<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\Record\Contract\RecordLookupInterface;
use App\Module\Record\UI\Api\RecordJson;

/**
 * A record as the MCP server gives it: the REST API's (RecordJson), with the names of the records
 * its relation and many-to-many fields point at, so that an assistant needs no call for each:
 *
 *     "values": {"department": "0198…"}, "names": {"department": {"0198…": "Sales"}}
 *
 * A name is the related record's label field, for whoever may read that record and that field. A
 * record without one is left out, whatever the reason (not theirs to read, deleted, no name): the
 * answer doesn't say which. One query for each object pointed at, however many the records.
 */
final readonly class McpRecordJson
{
    /** What the tools giving records say of the names. */
    public const string NAMES = 'The values of relations are ids; "names" gives, by field, the name of each related record you may read (id => name).';

    public function __construct(
        private RecordJson $json,
        private RecordLookupInterface $lookup,
        private RecordLabels $labels,
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private FieldAccessInterface $fields,
    ) {
    }

    /**
     * @param list<RecordOutput> $records of the object
     *
     * @return list<array<string, mixed>>
     */
    public function many(ObjectDefinitionDto $object, array $records): array
    {
        return $this->named($object, $this->json->many($object, $records), $this->names([[$object, $records]]));
    }

    /**
     * @return array<string, mixed>
     */
    public function one(ObjectDefinitionDto $object, RecordOutput $record): array
    {
        $json = $this->json->one($object, $record);
        // The rows given are those of the junctions the caller may read.
        $junctions = [];
        $read = [[$object, [$record]]];
        foreach (array_keys($json['rows'] ?? []) as $field) {
            $through = $object->field($field)->manyToMany()?->through;
            if (null !== $through) {
                $junctions[$field] = $this->metadata->getObject($through);
                $read[] = [$junctions[$field], $record->rows[$field] ?? []];
            }
        }
        $names = $this->names($read);
        $rows = $json['rows'] ?? [];
        foreach ($junctions as $field => $junction) {
            $rows[$field] = $this->named($junction, $rows[$field] ?? [], $names);
        }
        $named = $this->named($object, [$json], $names)[0];
        if ([] !== $rows) {
            $named['rows'] = $rows;
        }

        return $named;
    }

    /**
     * @param list<array<string, mixed>>           $jsons
     * @param array<string, array<string, string>> $names
     *
     * @return list<array<string, mixed>>
     */
    private function named(ObjectDefinitionDto $object, array $jsons, array $names): array
    {
        $targets = self::targets($object);
        foreach ($jsons as $i => $json) {
            $values = \is_array($json['values'] ?? null) ? $json['values'] : [];
            $related = [];
            foreach ($targets as $field => $target) {
                $found = array_intersect_key($names[$target] ?? [], array_flip(self::ids($values[$field] ?? null)));
                if ([] !== $found) {
                    // An object in JSON, even for the numbers of an integer key.
                    $related[$field] = (object) $found;
                }
            }
            if ([] !== $related) {
                $jsons[$i]['names'] = $related;
            }
        }

        return $jsons;
    }

    /**
     * @param list<array{ObjectDefinitionDto, list<RecordOutput>}> $read
     *
     * @return array<string, array<string, string>> object => id => name
     */
    private function names(array $read): array
    {
        $ids = [];
        foreach ($read as [$object, $records]) {
            foreach (self::targets($object) as $field => $target) {
                foreach ($records as $record) {
                    foreach (self::ids($record->values[$field] ?? null) as $id) {
                        $ids[$target][$id] = $id;
                    }
                }
            }
        }

        $names = [];
        foreach ($ids as $target => $of) {
            $names[$target] = $this->namesOf($target, array_values($of));
        }

        return $names;
    }

    /**
     * The names of records of an object, for those the caller may read.
     *
     * @param list<string> $ids
     *
     * @return array<string, string> id => name
     */
    public function namesOf(string $target, array $ids): array
    {
        if (!$this->metadata->hasObject($target) || !$this->access->canRecords($target, RecordAction::Read)) {
            return [];
        }
        $object = $this->metadata->getObject($target);
        $label = $this->labels->fieldFor($object);
        if (null === $label || !$this->fields->canRead($object, $label)) {
            return [];
        }

        // Only the records in their read scope; a short form of its id is no name.
        return array_filter(
            $this->lookup->labels($target, $ids),
            static fn (string $name, string|int $id): bool => RecordLabels::fallback((string) $id) !== $name,
            \ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @return array<string, string> relation and many-to-many field => the object it points at
     */
    private static function targets(ObjectDefinitionDto $object): array
    {
        $targets = [];
        foreach ($object->fields as $name => $field) {
            $target = $field->relation()->target ?? $field->manyToMany()?->target;
            if (null !== $target) {
                $targets[$name] = $target;
            }
        }

        return $targets;
    }

    /**
     * @return list<string>
     */
    private static function ids(mixed $value): array
    {
        return array_values(array_map(strval(...), array_filter(\is_array($value) ? $value : [$value], static fn (mixed $id): bool => \is_string($id) || \is_int($id))));
    }
}
