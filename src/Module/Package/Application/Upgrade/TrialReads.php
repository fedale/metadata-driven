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
 * - those of a field that becomes required or unique (and the field its condition reads);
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

        $reads = $written = [];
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
                if (\in_array(true, $change->rules(), true)) {
                    $condition = \is_array($new['condition'] ?? null) ? $new['condition']['field'] ?? null : null;
                    $reads[] = new RecordsRead($names->objectOfField($id), [$names->field($id), ...self::known([$condition], $names)], $path);
                }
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
        foreach ($this->copiedOn($steps, $theirs, $mine) as $object) {
            $written[$object] ??= 'spec.migrations';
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

        foreach ($this->deletedWith($seeds, $changes, $theirs, $mine, $items)['restricting'] as [$object, $field]) {
            $reads[] = new RecordsRead($object, [$field], 'seeds');
        }

        return $reads;
    }

    /**
     * The records an upgrade creates, changes and deletes, of the objects already here: those a
     * delete cascades to among them, as when deleting by hand.
     *
     * @param list<Change>                                           $changes those to apply
     * @param list<array{version: string, from: string, to: string}> $steps
     *
     * @return list<RecordsWritten>
     */
    public function writes(array $changes, SeedChanges $seeds, array $steps, Package $theirs, Package $mine, RequiredItems $items): array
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
        foreach ($this->deletedWith($seeds, $changes, $theirs, $mine, $items)['objects'] as $object) {
            $writes[] = new RecordsWritten($object, RecordAction::Delete, 'seeds');
        }
        foreach ($this->copiedOn($steps, $theirs, $mine) as $object) {
            $writes[] = new RecordsWritten($object, RecordAction::Update, 'spec.migrations');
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
     * The objects already here whose records the migration steps write: all of them, whether the
     * field copied from is here or new, and so empty.
     *
     * @param list<array{version: string, from: string, to: string}> $steps
     *
     * @return list<string>
     */
    private function copiedOn(array $steps, Package $theirs, Package $mine): array
    {
        $names = new CurrentNames($this->formatTypes);
        $names->learn($mine);
        $names->learn($theirs);
        $objects = [];
        foreach ($steps as $step) {
            if ($names->hasField($step['to']) && $this->metadata->hasObject($names->objectOfField($step['to']))) {
                $objects[] = $names->objectOfField($step['to']);
            }
        }

        return array_values(array_unique($objects));
    }

    /**
     * The objects already here whose records the upgrade's deletes reach, those they cascade to
     * included, and the fields that may stop them. By the rules of the new version, whose
     * relations are in place and filled before anything is deleted.
     *
     * @param list<Change> $changes
     *
     * @return array{objects: list<string>, restricting: list<array{string, string}>} the restricting: object, field
     */
    private function deletedWith(SeedChanges $seeds, array $changes, Package $theirs, Package $mine, RequiredItems $items): array
    {
        $here = new CurrentNames($this->formatTypes);
        $here->learn($mine);
        $pending = [];
        foreach ($seeds->deletes as [$object]) {
            if ($here->hasObject($object)) {
                $pending[] = $here->object($object);
            }
        }
        if ([] === $pending) {
            return ['objects' => [], 'restricting' => []];
        }

        $names = clone $here;
        $names->learn($theirs);
        $names->learnRequired($items);
        $rules = $added = [];
        foreach ($changes as $change) {
            $new = $change->theirs?->value;
            if ('field' !== $change->state()->kind || !\is_array($new) || !\in_array($type = $new['type'] ?? null, ['relation', 'many_to_many'], true)) {
                continue;
            }
            $id = $change->state()->id;
            $settings = $this->settings($type, $new['settings'] ?? null);
            if ($here->hasField($id)) {
                $rules[$here->objectOfField($id)][$here->field($id)] = $settings['onDelete'] ?? null;
            } elseif ('relation' === $type && $names->hasField($id) && \is_string($settings['target'] ?? null) && $names->hasObject($settings['target'])) {
                $added[$names->object($settings['target'])][] = [$names->objectOfField($id), $names->field($id), $settings['onDelete'] ?? null];
            }
        }

        $visited = $restricting = [];
        while (null !== $object = array_pop($pending)) {
            if (isset($visited[$object])) {
                continue;
            }
            $visited[$object] = true;
            $relations = $added[$object] ?? [];
            if ($this->metadata->hasObject($object)) {
                foreach ($this->metadata->incomingRelations($object) as $reference) {
                    $relations[] = [$reference->object->name, $reference->field->name, $rules[$reference->object->name][$reference->field->name] ?? $reference->settings->onDelete->value];
                }
                foreach ($this->metadata->incomingManyToMany($object) as $link) {
                    $rule = $rules[$link->object->name][$link->field->name] ?? $link->settings->onDelete->value;
                    if (!$link->settings->goesThrough() && ManyToManyOnDelete::Restrict->value === $rule) {
                        $restricting[] = [$link->object->name, $link->field->name];
                    }
                }
            }
            foreach ($relations as [$source, $field, $rule]) {
                if (OnDelete::Cascade->value === $rule) {
                    $pending[] = $source;
                } elseif (OnDelete::Restrict->value === $rule && $this->metadata->hasObject($source)) {
                    $restricting[] = [$source, $field];
                }
            }
        }

        return ['objects' => array_values(array_filter(array_keys($visited), $this->metadata->hasObject(...))), 'restricting' => $restricting];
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
