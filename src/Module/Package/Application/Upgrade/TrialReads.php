<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\ManyToManyOnDelete;
use App\Module\Metadata\Contract\Dto\OnDelete;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\RequiredItems;
use App\Module\Package\Application\RequiredPackages;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\SeedRecords;

/**
 * The records an install or an upgrade looks at besides those its seeds are about, known before
 * it is tried: refused, it says that a record is gone, how many share a value, how many refer to
 * another. Whoever tries it with an assistant must be allowed to read them (SeedRecordAccess).
 *
 * - the records of a required package a seed's relation points at, by their key;
 * - those of an object whose fields become unique together, or that is written while it has such
 *   a set or a unique field (a field left out of a new record takes its default);
 * - those holding an option the new version drops;
 * - those referring to a record the new version deletes, or to one deleted with it.
 */
final readonly class TrialReads
{
    public function __construct(
        private SeedRecords $seedRecords,
        private RequiredPackages $required,
        private MetadataRegistryInterface $metadata,
        private FieldTypeCatalogInterface $fieldTypes,
        private FieldTypeCatalog $formatTypes,
    ) {
    }

    /**
     * @param list<Package> $required the packages it requires, as installed
     *
     * @return list<RecordsRead>
     */
    public function ofInstall(Package $package, array $required, RequiredItems $items): array
    {
        $reads = [];
        foreach ($package->documentsOf(DocumentKind::Seed) as $seed) {
            $reads = [...$reads, ...$this->references($package, $seed, $this->seedRecords->of($package, $seed), $required, $items)];
        }

        return $reads;
    }

    /**
     * @param list<Change>                                           $changes  those to apply
     * @param list<array{version: string, from: string, to: string}> $steps
     * @param Package                                                $theirs   the new version
     * @param Package                                                $mine     what the instance holds
     * @param list<Package>                                          $required the packages it requires, as installed
     *
     * @return list<RecordsRead>
     */
    public function ofUpgrade(array $changes, SeedChanges $seeds, array $steps, Package $theirs, Package $mine, array $required, RequiredItems $items): array
    {
        $names = new CurrentNames($this->formatTypes);
        $names->learn($mine);

        $reads = $onDelete = $written = [];
        foreach ($changes as $change) {
            $new = $change->theirs?->value;
            $old = $change->mine?->value;
            if (!\is_array($new) || !\is_array($old)) {
                continue;
            }
            $id = $change->state()->id;
            $path = $change->state()->document->path;
            if ('object' === $change->state()->kind) {
                foreach (\is_array($new['unique_together'] ?? null) ? $new['unique_together'] : [] as $set) {
                    if (\is_array($set) && !\in_array($set, \is_array($old['unique_together'] ?? null) ? $old['unique_together'] : [], true)) {
                        // A field the new version adds holds nothing yet.
                        $reads[] = new RecordsRead($names->object($id), self::known($set, $names), $path);
                    }
                }
            } elseif ('field' === $change->state()->kind) {
                $type = \is_string($new['type'] ?? null) ? $new['type'] : '';
                $settings = $this->settings($type, $new['settings'] ?? null);
                if ([] !== array_diff($this->fieldTypes->conditionValues($type, $this->settings($type, $old['settings'] ?? null)) ?? [], $this->fieldTypes->conditionValues($type, $settings) ?? [])) {
                    $reads[] = new RecordsRead($names->objectOfField($id), [$names->field($id)], $path);
                }
                // The rule a delete follows, when this version changes it.
                $onDelete[$names->objectOfField($id)][$names->field($id)] = $settings['onDelete'] ?? null;
            }
        }

        foreach ($theirs->documentsOf(DocumentKind::Seed) as $seed) {
            $rows = array_intersect_key($this->seedRecords->of($theirs, $seed), $seeds->writes[$seed->path] ?? []);
            if ([] === $rows) {
                continue;
            }
            $reads = [...$reads, ...$this->references($theirs, $seed, array_values($rows), $required, $items)];
            $object = \is_string($seed->spec['object'] ?? null) ? $seed->spec['object'] : '';
            if ($names->hasObject($object)) {
                $written[$names->object($object)] = $seed->path;
            }
        }
        foreach ($steps as $step) {
            if ($names->hasField($step['from'])) {
                $written[$names->objectOfField($step['from'])] ??= 'spec.migrations';
            }
        }
        // A record written is compared with the others on what its object already has unique.
        foreach ($written as $object => $path) {
            $definition = $this->metadata->getObject($object);
            foreach ($definition->uniqueTogether as $set) {
                $reads[] = new RecordsRead($object, $set, $path);
            }
            foreach ($definition->fields as $name => $field) {
                if ($field->isUnique) {
                    $reads[] = new RecordsRead($object, [$name], $path);
                }
            }
        }

        $visited = [];
        foreach ($seeds->deletes as [$object]) {
            if ($names->hasObject($object)) {
                $reads = [...$reads, ...$this->referring($names->object($object), $onDelete, $visited)];
            }
        }

        return $reads;
    }

    /**
     * The records an upgrade creates, changes and deletes, of the objects already here.
     *
     * @param list<array{version: string, from: string, to: string}> $steps
     *
     * @return list<RecordsWritten>
     */
    public function writes(SeedChanges $seeds, array $steps, Package $theirs, Package $mine): array
    {
        $names = new CurrentNames($this->formatTypes);
        $names->learn($mine);
        $writes = [];
        foreach ($theirs->documentsOf(DocumentKind::Seed) as $seed) {
            $object = \is_string($seed->spec['object'] ?? null) ? $seed->spec['object'] : '';
            if ($names->hasObject($object)) {
                foreach ($seeds->writes[$seed->path] ?? [] as $record) {
                    $writes[] = new RecordsWritten($names->object($object), null === $record ? RecordAction::Create : RecordAction::Update, $seed->path);
                }
            }
        }
        foreach ($seeds->deletes as [$object]) {
            if ($names->hasObject($object)) {
                $writes[] = new RecordsWritten($names->object($object), RecordAction::Delete, 'seeds');
            }
        }
        foreach ($steps as $step) {
            if ($names->hasField($step['from'])) {
                $writes[] = new RecordsWritten($names->objectOfField($step['from']), RecordAction::Update, 'spec.migrations');
            }
        }

        return $writes;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<Package>              $required
     *
     * @return list<RecordsRead>
     */
    private function references(Package $package, Document $seed, array $rows, array $required, RequiredItems $items): array
    {
        $filled = [];
        foreach ($rows as $row) {
            $filled += array_filter($row, static fn (mixed $value): bool => null !== $value && '' !== $value && [] !== $value);
        }
        $reads = [];
        foreach ($package->documentsOf(DocumentKind::Object) as $object) {
            if ($object->id !== ($seed->spec['object'] ?? null)) {
                continue;
            }
            foreach (\is_array($object->spec['fields'] ?? null) ? $object->spec['fields'] : [] as $field) {
                if (!\is_array($field) || !\in_array($field['type'] ?? null, ['relation', 'many_to_many'], true) || !\is_string($field['name'] ?? null) || !isset($filled[$field['name']])) {
                    continue;
                }
                $target = \is_array($field['settings'] ?? null) ? $field['settings']['target'] ?? null : null;
                $name = \is_string($target) ? $items->object($target) : null;
                if (\is_string($target) && null !== $name) {
                    $key = $this->required->keyOf($target, $required, $items);
                    $reads[] = new RecordsRead($name, null === $key ? [] : [$key], $seed->path);
                }
            }
        }

        return $reads;
    }

    /**
     * The records that may stop a delete, and those of the objects it cascades to.
     *
     * @param array<string, array<string, mixed>> $onDelete the rules this version changes: object => field => rule
     * @param array<string, true>                 $visited
     *
     * @return list<RecordsRead>
     */
    private function referring(string $object, array $onDelete, array &$visited): array
    {
        if (isset($visited[$object])) {
            return [];
        }
        $visited[$object] = true;
        $reads = [];
        foreach ($this->metadata->incomingRelations($object) as $reference) {
            $rule = $onDelete[$reference->object->name][$reference->field->name] ?? $reference->settings->onDelete->value;
            if (OnDelete::Restrict->value === $rule) {
                $reads[] = new RecordsRead($reference->object->name, [$reference->field->name], 'seeds');
            } elseif (OnDelete::Cascade->value === $rule) {
                $reads = [...$reads, ...$this->referring($reference->object->name, $onDelete, $visited)];
            }
        }
        foreach ($this->metadata->incomingManyToMany($object) as $link) {
            $rule = $onDelete[$link->object->name][$link->field->name] ?? $link->settings->onDelete->value;
            if (!$link->settings->goesThrough() && ManyToManyOnDelete::Restrict->value === $rule) {
                $reads[] = new RecordsRead($link->object->name, [$link->field->name], 'seeds');
            }
        }

        return $reads;
    }

    /**
     * @return array<string, mixed> with the defaults of the type
     */
    private function settings(string $type, mixed $settings): array
    {
        $keyed = [];
        foreach (\is_array($settings) ? $settings : [] as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed + $this->fieldTypes->defaultSettings($type);
    }

    /**
     * @param array<mixed> $ids
     *
     * @return list<string> the names here of the fields it has
     */
    private static function known(array $ids, CurrentNames $names): array
    {
        $known = [];
        foreach ($ids as $id) {
            if (\is_string($id) && $names->hasField($id)) {
                $known[] = $names->field($id);
            }
        }

        return $known;
    }
}
