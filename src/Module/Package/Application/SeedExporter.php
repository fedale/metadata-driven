<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\File\Contract\FileStorageInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Package\Domain\Exception\InvalidExport;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\PackageFile;
use Fedale\PackageFormat\SeedRecords;
use Fedale\PackageFormat\StringFile;

/**
 * Writes the records of exported objects as seeds: one CSV file per object, its files copied
 * into the package. Records point at each other by key, as an install reads them back: a
 * relation is written as the key of its record, a many-to-many field as keys separated by "|".
 *
 * @internal used by PackageExporter
 */
final class SeedExporter
{
    public function __construct(
        private readonly RecordFinderInterface $records,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly FileStorageInterface $files,
    ) {
    }

    /**
     * @param array<string, ObjectDefinitionDto>   $objects  the exported objects, by name
     * @param array<string, string|null>           $seeds    object name => its key field, null for the first unique one
     * @param array<string, array<string, string>> $required the records of the required packages' objects a
     *                                                       record may point at: object name => record id => key
     * @param list<string>                         $samples  the objects whose records are exported as samples
     * @param array<string, true>                  $loaded   the ids of the records here that are samples of an
     *                                                       installed package: no seed takes them, being examples
     *
     * @return array{list<Document>, array<string, PackageFile>}
     *
     * @throws InvalidExport
     */
    public function export(string $prefix, array $objects, array $seeds, ItemReferences $refs, array $required = [], array $samples = [], array $loaded = []): array
    {
        $keys = [];
        $records = [];
        foreach ($seeds as $name => $key) {
            $object = $objects[$name] ?? throw InvalidExport::seedOfNoObject($name);
            $key = $this->keyField($object, $key);
            $records[$name] = [];
            foreach ($this->records->each($name) as $record) {
                if (isset($loaded[$record->id])) {
                    continue;
                }
                $value = self::text($record->values[$key->name] ?? null, $key);
                if (null === $value || '' === trim($value)) {
                    throw InvalidExport::recordWithoutKey($name, $key->name, $record->id);
                }
                $keys[$name][$record->id] = $value;
                $records[$name][] = $record;
            }
            $seeds[$name] = $key->name;
        }
        $samples = array_values(array_unique($samples));
        foreach ($samples as $name) {
            if (isset($seeds[$name])) {
                throw InvalidExport::seedAndSample($name);
            }
            if (!isset($objects[$name])) {
                throw InvalidExport::seedOfNoObject($name);
            }
            $records[$name] = [];
            foreach ($this->records->each($name) as $record) {
                $records[$name][] = $record;
                $keys[$name][$record->id] = \sprintf('%s-%d', $name, \count($records[$name]));
            }
            $keys[$name] ??= [];
        }

        $documents = [];
        $files = [];
        foreach ($seeds as $name => $key) {
            $object = $objects[$name];
            $fields = $this->exportedFields($object);
            $rows = [];
            foreach ($records[$name] as $record) {
                $row = [];
                foreach ($fields as $field) {
                    $row[$field->name] = $this->cell($object, $field, $record, $keys, $required, $files, $loaded);
                }
                $rows[] = $row;
            }
            [$fields, $rows] = self::withoutIdleSystemFields($fields, $rows);
            $source = \sprintf('seeds/%s.csv', $name);
            $files[$source] = new StringFile(SeedRecords::toCsv(array_keys($fields), $rows));
            $documents[] = new Document(DocumentKind::Seed, \sprintf('%s.seed.%s', $prefix, $name), [
                'object' => $refs->object($name),
                'key' => $key,
                'source' => $source,
            ], \sprintf('seeds/%s.yaml', $name));
        }

        foreach ($samples as $name) {
            $object = $objects[$name];
            // A sample holds no file.
            $fields = array_filter($this->exportedFields($object), static fn (FieldDefinitionDto $field): bool => 'file' !== $field->type);
            $rows = [];
            foreach ($records[$name] as $record) {
                $row = [SeedRecords::SAMPLE_KEY => $keys[$name][$record->id]];
                foreach ($fields as $field) {
                    $row[$field->name] = $this->cell($object, $field, $record, $keys, $required, $files, $loaded);
                }
                $rows[] = $row;
            }
            [$fields, $rows] = self::withoutIdleSystemFields($fields, $rows);
            $source = \sprintf('seeds/%s_sample.csv', $name);
            $files[$source] = new StringFile(SeedRecords::toCsv([SeedRecords::SAMPLE_KEY, ...array_keys($fields)], $rows));
            $documents[] = new Document(DocumentKind::Seed, \sprintf('%s.seed.%s_sample', $prefix, $name), [
                'object' => $refs->object($name),
                'mode' => SeedRecords::SAMPLE,
                'source' => $source,
            ], \sprintf('seeds/%s_sample.yaml', $name));
        }

        return [$documents, $files];
    }

    /**
     * A system field true in every record says nothing: the records installed get true.
     *
     * @param array<string, FieldDefinitionDto> $fields
     * @param list<array<string, string|null>>  $rows
     *
     * @return array{array<string, FieldDefinitionDto>, list<array<string, string|null>>}
     */
    private static function withoutIdleSystemFields(array $fields, array $rows): array
    {
        foreach ($fields as $name => $field) {
            if ($field->isSystem && [] === array_filter($rows, static fn (array $row): bool => 'true' !== $row[$name])) {
                unset($fields[$name]);
                $rows = array_map(static fn (array $row): array => array_diff_key($row, [$name => true]), $rows);
            }
        }

        return [$fields, $rows];
    }

    /**
     * The key named, or else the first unique field: it must be unique, and readable.
     */
    private function keyField(ObjectDefinitionDto $object, ?string $name): FieldDefinitionDto
    {
        if (null !== $name) {
            $field = $object->fields[$name] ?? throw InvalidExport::noKey($object->name, \sprintf('it has no field "%s"', $name));
            if (!$field->isUnique || $this->fieldTypes->get($field->type)->isWriteOnly()) {
                throw InvalidExport::noKey($object->name, \sprintf('"%s" is not a unique field', $name));
            }

            return $field;
        }
        foreach ($this->exportedFields($object) as $field) {
            if ($field->isUnique) {
                return $field;
            }
        }

        throw InvalidExport::noKey($object->name, 'it has no unique field');
    }

    /**
     * The fields a seed writes, in their order: every one but the write-only ones (a password's
     * hash is never read back).
     *
     * @return array<string, FieldDefinitionDto>
     */
    private function exportedFields(ObjectDefinitionDto $object): array
    {
        // A formula is computed where the seeds land: nothing to export.
        $fields = array_filter($object->fields, fn (FieldDefinitionDto $field): bool => !$field->isComputed() && !$this->fieldTypes->get($field->type)->isWriteOnly());
        uasort($fields, static fn (FieldDefinitionDto $a, FieldDefinitionDto $b): int => [$a->isSystem, $a->position] <=> [$b->isSystem, $b->position]);

        return $fields;
    }

    /**
     * @param array<string, array<string, string>> $keys     object name => record id => key
     * @param array<string, array<string, string>> $required the same, of the required packages' objects
     * @param array<string, PackageFile>           $files    the files of the package, filled here
     * @param array<string, true>                  $loaded   the ids of the records that are samples here
     */
    private function cell(ObjectDefinitionDto $object, FieldDefinitionDto $field, RecordOutput $record, array $keys, array $required, array &$files, array $loaded = []): ?string
    {
        $value = $record->values[$field->name] ?? null;
        if (null === $value || [] === $value) {
            return null;
        }
        $target = $field->target();
        if (null !== $target) {
            $exported = isset($keys[$target]);
            if (!$exported && !isset($required[$target])) {
                throw InvalidExport::seedOutsideTheExport($object->name, $field->name, $target);
            }
            $references = [];
            foreach (\is_array($value) ? $value : [$value] as $id) {
                $reference = \is_string($id) ? (($exported ? $keys[$target] : $required[$target])[$id] ?? null) : null;
                // A link to a record in the bin: the record is not exported, nor is the link. A
                // required package's record must be one it seeds, the install finding it by key.
                if (null === $reference && !$exported) {
                    throw InvalidExport::unseededRecord($object->name, $field->name, $target, \is_string($id) ? $id : '?');
                }
                if (null === $reference && \is_string($id) && isset($loaded[$id])) {
                    throw InvalidExport::pointsAtSample($object->name, $field->name, $target, $id);
                }
                if (null === $reference) {
                    continue;
                }
                if (null !== $field->manyToMany() && str_contains($reference, SeedRecords::LIST_SEPARATOR)) {
                    throw InvalidExport::keyWithSeparator($target, $reference);
                }
                $references[] = $reference;
            }

            return [] === $references ? null : implode(SeedRecords::LIST_SEPARATOR, $references);
        }
        if ('tags' === $field->type) {
            $labels = \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [];
            foreach ($labels as $label) {
                if (str_contains($label, SeedRecords::LIST_SEPARATOR)) {
                    throw InvalidExport::labelWithSeparator($object->name, $field->name, $label);
                }
            }

            return [] === $labels ? null : implode(SeedRecords::LIST_SEPARATOR, $labels);
        }
        if ('file' === $field->type) {
            $paths = [];
            foreach (\is_array($value) ? $value : [$value] as $id) {
                $stored = \is_string($id) ? $this->files->find($id) : null;
                if (null === $stored) {
                    continue;
                }
                // One directory per file: two files of one name do not clash, and the name stays.
                $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $stored->originalName), '._') ?: 'file';
                $path = \sprintf('files/%s/%s/%s', $object->name, $stored->id, $name);
                $files[$path] = new StoredPackageFile($this->files, $stored->id);
                $paths[] = $path;
            }

            return [] === $paths ? null : implode(SeedRecords::LIST_SEPARATOR, $paths);
        }

        return self::text($value, $field);
    }

    /**
     * A plain value as a CSV cell, written so that an install reads it back the same.
     */
    private static function text(mixed $value, FieldDefinitionDto $field): ?string
    {
        return match (true) {
            null === $value => null,
            \is_bool($value) => $value ? 'true' : 'false',
            // A time of day is written as a time, as the CSV import reads it.
            $value instanceof \DateTimeInterface && 'time' === $field->type => $value->format(true === ($field->settings['seconds'] ?? false) ? 'H:i:s' : 'H:i'),
            $value instanceof \DateTimeInterface => $value->format(true === ($field->settings['includeTime'] ?? false) ? 'Y-m-d H:i:s' : 'Y-m-d'),
            \is_scalar($value) => (string) $value,
            default => throw new \LogicException(\sprintf('Field "%s" holds a value a seed cannot write.', $field->name)),
        };
    }
}
