<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\FieldType\Contract\Dto\FileUpload;
use App\Module\FieldType\Contract\IsoCodesInterface;
use App\Module\Metadata\Contract\StableMetadataInterface;
use App\Module\Package\Application\Upgrade\CurrentNames;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordEventScopeInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Shared\Message\Message;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\RelativeDate;
use Fedale\PackageFormat\SeedRecords;
use Symfony\Component\Clock\ClockInterface;

/**
 * Writes the records of a package's seeds, through the record pipeline: every record is
 * validated by the rules of its object, and its files are stored as uploads are.
 *
 * Records point at each other by key: a relation holds the key of a record of the target's
 * seed, a many-to-many field a list of keys. So a seed is written after the seeds it points at;
 * a reference to a record of the same seed not written yet (a category's parent below it) is
 * set once the whole seed is written.
 *
 * @internal used by PackageInstaller, inside its transaction, on a checked package
 */
final class SeedWriter
{
    public function __construct(
        private readonly RecordManagerInterface $records,
        private readonly SeedRecords $seedRecords,
        private readonly RecordEventScopeInterface $events,
        private readonly IsoCodesInterface $isoCodes,
        private readonly StableMetadataInterface $metadata,
        private readonly OperationMonitor $monitor,
        private readonly FormatsInterface $formats,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, array<int, string|null>>|null $only the records written, by seed path and
     *                                                          index: the id of the record each updates,
     *                                                          null to create one; null to create every
     *                                                          record of every seed (an install)
     * @param array<string, array<string, string>>        $keys object id => key => record id, for the
     *                                                          records already there (an upgrade)
     * @param CurrentNames|null                           $here the names the objects and fields have in
     *                                                          this instance, which may have renamed
     *                                                          them (an upgrade); null for the package's
     *
     * The samples are left out: writeSamples()
     */
    public function write(Package $package, PackageNames $names, ?array $only = null, array $keys = [], ?CurrentNames $here = null): WrittenSeeds
    {
        return $this->writeSeeds(SampleRecords::neededSeeds($package), $package, $names, $only, $keys, $here);
    }

    /**
     * Every sample record of the package, once the records it needs are there: their dates may be
     * told from today, in the workspace's time zone.
     *
     * @param array<string, array<string, string>> $keys object id => key => record id, for the records
     *                                                   the samples may point at
     * @param CurrentNames|null                    $here as write()
     */
    public function writeSamples(Package $package, PackageNames $names, array $keys, ?CurrentNames $here = null): WrittenSeeds
    {
        return $this->writeSeeds(SampleRecords::seeds($package), $package, $names, null, $keys, $here);
    }

    /**
     * @param list<Document>                              $seeds
     * @param array<string, array<int, string|null>>|null $only
     * @param array<string, array<string, string>>        $keys
     */
    private function writeSeeds(array $seeds, Package $package, PackageNames $names, ?array $only, array $keys, ?CurrentNames $here): WrittenSeeds
    {
        // The same day for all of them, should midnight pass meanwhile.
        $today = $this->clock->now()->setTimezone($this->formats->forAccount([], 'en')->zone());
        $fields = [];
        foreach ($package->documentsOf(DocumentKind::Object) as $object) {
            foreach (\is_array($object->spec['fields'] ?? null) ? $object->spec['fields'] : [] as $field) {
                if (\is_array($field) && \is_string($field['name'] ?? null)) {
                    $fields[$object->id][$field['name']] = $field;
                }
            }
        }

        $count = 0;
        $ids = [];
        foreach ($this->inOrder($seeds, $fields) as $seed) {
            $object = self::string($seed->spec['object'] ?? null);
            $key = SeedRecords::keyOf($seed);
            $objectName = null === $here ? $names->object($object) : $here->object($object);
            $deferred = [];
            $records = $this->seedRecords->of($package, $seed);
            $total = null === $only ? \count($records) : \count($only[$seed->path] ?? []);
            foreach ($records as $i => $record) {
                if (null !== $only && !\array_key_exists($i, $only[$seed->path] ?? [])) {
                    continue;
                }
                $this->monitor->record($objectName, $total);
                $existing = null === $only ? null : $only[$seed->path][$i];
                [$values, $later] = $this->values($seed, $i, $package, $object, $record, $fields[$object] ?? [], $keys, null !== $existing, $today);
                $id = $this->save($seed, $i, $objectName, $existing, self::named($values, $fields[$object] ?? [], $here));
                $value = trim(self::string(self::scalar($record[$key] ?? null)));
                $keys[$object][$value] = $ids[$object][$value] = $id;
                if ([] !== $later) {
                    $deferred[] = [$i, $id, $later];
                }
                ++$count;
            }
            // The references within the seed, now that each of its records exists.
            foreach ($deferred as [$i, $id, $later]) {
                $values = [];
                foreach ($later as $name => [$type, $references]) {
                    $targets = array_map(static fn (string $reference): string => $keys[$object][$reference] ?? throw self::keyMissing($seed, $i, $name, $object, $reference), $references);
                    $values[$name] = 'many_to_many' === $type ? $targets : ($targets[0] ?? null);
                }
                $this->save($seed, $i, $objectName, $id, self::named($values, $fields[$object] ?? [], $here));
            }
        }

        return new WrittenSeeds($count, $ids);
    }

    /**
     * A record's values as the record pipeline takes them: keys turned into record ids, paths
     * into uploads; empty values left out, so that defaults apply. References to the record's
     * own seed are returned apart, to set once the seed is written.
     *
     * @param array<string, mixed>                 $record
     * @param array<string, array<mixed>>          $fields the object's fields, by name
     * @param array<string, array<string, string>> $keys   object id => key => record id
     * @param bool                                 $update the record exists: an empty value clears its field
     * @param \DateTimeImmutable                   $today  what a sample's relative dates count from
     *
     * @return array{array<string, mixed>, array<string, array{string, list<string>}>}
     */
    private function values(Document $seed, int $i, Package $package, string $object, array $record, array $fields, array $keys, bool $update, \DateTimeImmutable $today): array
    {
        $values = [];
        $later = [];
        $sample = SeedRecords::isSample($seed);
        foreach ($record as $name => $value) {
            // What names a sample in the package is no value of the record.
            if ($sample && SeedRecords::SAMPLE_KEY === $name) {
                continue;
            }
            if (null === $value || '' === $value) {
                if ($update) {
                    $values[$name] = null;
                }
                continue;
            }
            $field = $fields[$name] ?? [];
            $type = $field['type'] ?? null;
            $settings = \is_array($field['settings'] ?? null) ? $field['settings'] : [];
            if ('relation' === $type || 'many_to_many' === $type) {
                $target = self::string($settings['target'] ?? null);
                $references = 'many_to_many' === $type ? SeedRecords::list($value) : [trim(self::string(self::scalar($value)))];
                if ($target === $object) {
                    $later[$name] = [$type, $references];
                    continue;
                }
                $ids = [];
                foreach ($references as $reference) {
                    // At install the checker has made sure of it; at an upgrade, the user may have
                    // deleted the record since.
                    $ids[] = $keys[$target][$reference] ?? throw self::keyMissing($seed, $i, $name, $target, $reference);
                }
                $values[$name] = 'many_to_many' === $type ? $ids : $ids[0];
                continue;
            }
            // Labels: a YAML list, or separated by "|" in a CSV cell.
            if ('tags' === $type) {
                $values[$name] = SeedRecords::list($value);
                continue;
            }
            if ('file' === $type) {
                $uploads = array_map(fn (string $path): FileUpload => new FileUpload($package->file($path) ?? throw new \LogicException(\sprintf('No file "%s" in the package.', $path)), basename($path)), SeedRecords::list($value));
                $values[$name] = true === ($settings['multiple'] ?? false) ? $uploads : $uploads[0];
                continue;
            }
            if ($sample && 'date' === $type && \is_string($value) && null !== ($relative = RelativeDate::parse($value))) {
                // A day as it is; a moment, in UTC, as the packages write them.
                $values[$name] = true === ($settings['includeTime'] ?? false)
                    ? $relative->from($today)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
                    : $relative->from($today)->format('Y-m-d');
                continue;
            }
            // A country, a language, a currency: its code, or its name (the export writes codes).
            $values[$name] = \is_string($value) && \is_string($type) ? $this->isoCodes->code($type, $value) ?? $value : $value;
        }

        return [$values, $later];
    }

    /**
     * @param array<Document>                            $seeds
     * @param array<string, array<string, array<mixed>>> $fields object id => field name => field
     *
     * @return list<Document> each after the seeds its records point at
     */
    private function inOrder(array $seeds, array $fields): array
    {
        $pending = [];
        foreach ($seeds as $seed) {
            $object = self::string($seed->spec['object'] ?? null);
            $targets = [];
            foreach ($fields[$object] ?? [] as $field) {
                $target = \is_array($field['settings'] ?? null) ? ($field['settings']['target'] ?? null) : null;
                if (\in_array($field['type'] ?? null, ['relation', 'many_to_many'], true) && \is_string($target) && $target !== $object) {
                    $targets[] = $target;
                }
            }
            $pending[$object] = [$seed, $targets];
        }

        $ordered = [];
        while ([] !== $pending) {
            // A target without a seed holds no record a seed could point at: no need to wait for it.
            $ready = array_filter($pending, static fn (array $entry): bool => [] === array_intersect($entry[1], array_keys($pending)));
            if ([] === $ready) {
                [$seed] = reset($pending);
                throw InstallRefused::at($seed->path, 'spec.object', new Message('package.install.seed_cycle', 'Its records and those of another seed point at each other: one of the two references must be left empty.'));
            }
            foreach ($ready as $object => [$seed]) {
                $ordered[] = $seed;
                unset($pending[$object]);
            }
        }

        return $ordered;
    }

    /**
     * The values under the names their fields have here; those of a field archived here left out.
     *
     * @param array<string, mixed>        $values
     * @param array<string, array<mixed>> $fields the object's fields in the package, by name
     *
     * @return array<string, mixed>
     */
    private static function named(array $values, array $fields, ?CurrentNames $here): array
    {
        if (null === $here) {
            return $values;
        }
        $named = [];
        foreach ($values as $name => $value) {
            $id = $fields[$name]['id'] ?? null;
            if (!\is_string($id)) {
                $named[$name] = $value;
            } elseif ($here->hasField($id)) {
                $named[$here->field($id)] = $value;
            }
        }

        return $named;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function save(Document $seed, int $i, string $objectName, ?string $id, array $values): string
    {
        try {
            // A package's records are installed, not written by anyone: no workflow runs on them.
            // Writing one reads the metadata a dozen times, and changes none of it.
            return $this->metadata->duringOneState(fn (): string => $this->events->withoutEvents(fn (): string => null === $id
                ? $this->records->create(new RecordInput($objectName, $values))->id
                : $this->records->update($id, new RecordInput($objectName, $values))->id));
        } catch (RecordValidationFailed $e) {
            // The validators' messages come translated already: they stay as they are.
            throw InstallRefused::at($seed->path, self::at($seed, $i), implode(' ', array_map(static fn (string $field, array $messages): string => \sprintf('%s: %s', '' === $field ? 'record' : $field, implode(' ', $messages)), array_keys($e->errors), $e->errors)));
        }
    }

    private static function keyMissing(Document $seed, int $i, string $field, string $object, string $key): InstallRefused
    {
        return InstallRefused::at($seed->path, self::at($seed, $i).'.'.$field, new Message('package.install.seed_key_missing', 'No record of "%object%" has the key "%key%".', ['object' => $object, 'key' => $key]));
    }

    /**
     * Where a record is: "spec.records.0" inline, "seeds/products.csv:2" in a CSV file.
     */
    private static function at(Document $seed, int $i): string
    {
        return \is_string($seed->spec['source'] ?? null) ? \sprintf('%s:%d', $seed->spec['source'], $i + 2) : \sprintf('spec.records.%d', $i);
    }

    private static function scalar(mixed $value): ?string
    {
        return \is_scalar($value) ? (string) $value : null;
    }

    private static function string(mixed $value): string
    {
        // The checker has validated the package: a miss is a bug.
        return \is_string($value) ? $value : throw new \LogicException('A value the checker requires is missing.');
    }
}
