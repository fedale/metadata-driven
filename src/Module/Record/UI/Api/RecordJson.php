<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\Dto\ColumnType;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\File\Contract\Dto\StoredFile;
use App\Module\File\Contract\FileStorageInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordOutput;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A record as the REST API gives it (docs/api.md, "A record"): its id, its dates, its values as
 * the CSV import takes them (a select's key, a date Y-m-d, a date and time ISO 8601 with its
 * offset, a time H:i or H:i:s, a decimal number as a string, a relation's id, a many-to-many's
 * ids, a file as {id, name, size, type, url}). A field the reader may not read is not there:
 * the record pipeline has taken it out already. Read one by one, a record also gives the rows of
 * each many-to-many field going through a junction object, as records of that object, when its
 * reader may read that object.
 */
final readonly class RecordJson
{
    public function __construct(
        private FieldTypeRegistryInterface $fieldTypes,
        private FileStorageInterface $files,
        private MetadataRegistryInterface $metadata,
        private UrlGeneratorInterface $urls,
        private AccessCheckerInterface $access,
    ) {
    }

    /**
     * @param list<RecordOutput> $records of the object
     *
     * @return list<array<string, mixed>>
     */
    public function many(ObjectDefinitionDto $object, array $records): array
    {
        $files = $this->files($object, $records);

        return array_map(fn (RecordOutput $record): array => $this->record($object, $record, $files), $records);
    }

    /**
     * @return array{id: string, createdAt: string, updatedAt: string, values: array<string, mixed>, rows?: array<string, list<array<string, mixed>>>}
     */
    public function one(ObjectDefinitionDto $object, RecordOutput $record): array
    {
        $json = $this->record($object, $record, $this->files($object, [$record]));
        $rows = [];
        foreach ($record->rows as $name => $junctionRows) {
            $through = $object->hasField($name) ? $object->field($name)->manyToMany()?->through : null;
            // The junction's records are its object's: read with its read permission only.
            if (null !== $through && $this->access->canRecords($through, RecordAction::Read)) {
                $rows[$name] = $this->many($this->metadata->getObject($through), $junctionRows);
            }
        }
        if ([] !== $rows) {
            $json['rows'] = $rows;
        }

        return $json;
    }

    /**
     * @param array<string, StoredFile> $files
     *
     * @return array{id: string, createdAt: string, updatedAt: string, values: array<string, mixed>}
     */
    private function record(ObjectDefinitionDto $object, RecordOutput $record, array $files): array
    {
        $values = [];
        foreach ($record->values as $name => $value) {
            if ($object->hasField($name)) {
                $values[$name] = $this->value($object->field($name), $value, $files);
            }
        }

        return [
            'id' => $record->id,
            'createdAt' => $record->createdAt->format(\DATE_ATOM),
            'updatedAt' => $record->updatedAt->format(\DATE_ATOM),
            'values' => $values,
        ];
    }

    /**
     * @param array<string, StoredFile> $files
     */
    private function value(FieldDefinitionDto $field, mixed $value, array $files): mixed
    {
        if (null === $value) {
            return null;
        }
        if ($this->isFile($field)) {
            $list = array_values(array_filter(array_map(
                fn (string $id): ?array => isset($files[$id]) ? $this->file($files[$id]) : null,
                self::ids($value),
            )));

            return null === $field->fileList() ? ($list[0] ?? null) : $list;
        }
        if ($value instanceof \DateTimeInterface) {
            return match ($this->fieldTypes->get($field->type)->columnSpec($field->settings)->type) {
                ColumnType::Date => $value->format('Y-m-d'),
                ColumnType::Time => $value->format(true === ($field->settings['seconds'] ?? false) ? 'H:i:s' : 'H:i'),
                default => $value->format(\DATE_ATOM),
            };
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function file(StoredFile $file): array
    {
        return [
            'id' => $file->id,
            'name' => $file->originalName,
            'size' => $file->size,
            'type' => $file->mimeType,
            'url' => $this->urls->generate('api_file', ['id' => $file->id], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    /**
     * The files the records' file fields hold, in one query.
     *
     * @param list<RecordOutput> $records
     *
     * @return array<string, StoredFile>
     */
    private function files(ObjectDefinitionDto $object, array $records): array
    {
        $ids = [];
        foreach ($object->fields as $name => $field) {
            if ($this->isFile($field)) {
                foreach ($records as $record) {
                    array_push($ids, ...self::ids($record->values[$name] ?? null));
                }
            }
        }

        return [] === $ids ? [] : $this->files->findMany(array_values(array_unique($ids)));
    }

    private function isFile(FieldDefinitionDto $field): bool
    {
        return 'file' === $field->type;
    }

    /**
     * @return list<string>
     */
    private static function ids(mixed $value): array
    {
        return array_values(array_filter(\is_array($value) ? $value : [$value], \is_string(...)));
    }
}
