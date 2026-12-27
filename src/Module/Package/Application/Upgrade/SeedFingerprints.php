<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

use App\Module\Package\Application\SampleRecords;
use App\Module\Package\Application\SeedNames;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use Fedale\PackageFormat\Package;

/**
 * A fingerprint of each record a seed wrote, by its key: what the record held then, in the
 * fields of the package. An upgrade compares it with the record now to tell whether the user
 * changed it: values written in a CSV file ("4") and stored ones (4, a date, an id) do not
 * compare, their fingerprints do.
 *
 * A field the user added to the object is left out: changing it changes nothing of the
 * package's.
 */
final class SeedFingerprints
{
    public function __construct(
        private readonly RecordFinderInterface $records,
    ) {
    }

    /**
     * @param Package $base    the items the snapshot keeps (Snapshot::of()): the fields' names in a
     *                         fingerprint
     * @param Package $package the version installed, for its seeds
     * @param Package $owned   what the instance holds of the package: the names here
     *
     * @return array<string, array<string, string>> seed path => key => fingerprint, the samples' left out (SampleRecords)
     */
    public function of(Package $base, Package $package, Package $owned): array
    {
        $fingerprints = [];
        foreach (SampleRecords::neededSeeds($package) as $seed) {
            $object = SeedNames::object($owned, $seed->spec['object'] ?? null);
            if (null === $object) {
                continue;
            }
            $key = \is_string($seed->spec['key'] ?? null) ? $seed->spec['key'] : '';
            $key = SeedNames::between(SeedNames::object($package, $object->id), $object)[$key] ?? $key;
            $names = SeedNames::between(SeedNames::object($base, $object->id), $object);
            $fingerprints[$seed->path] = [];
            foreach ($this->current(self::string($object->spec['name'] ?? null), $key) as $value => $record) {
                $fingerprints[$seed->path][$value] = self::fingerprint($record, $names);
            }
        }

        return $fingerprints;
    }

    /**
     * The records the package needs that are here, found by the value of their key, for the
     * references to them; those of an object archived here left out.
     *
     * @return array<string, array<string, string>> object id => key => record id
     */
    public function keys(Package $package, CurrentNames $names): array
    {
        $keys = [];
        foreach (SampleRecords::neededSeeds($package) as $seed) {
            $object = self::string($seed->spec['object'] ?? null);
            if (!$names->hasObject($object)) {
                continue;
            }
            $key = self::string($seed->spec['key'] ?? null);
            $keyId = SeedNames::ids(SeedNames::object($package, $object))[$key] ?? null;
            foreach ($this->current($names->object($object), null !== $keyId && $names->hasField($keyId) ? $names->field($keyId) : $key) as $value => $record) {
                $keys[$object][(string) $value] = $record->id;
            }
        }

        return $keys;
    }

    /**
     * The live records of an object, by the value of their key.
     *
     * @return array<string, RecordOutput>
     */
    public function current(string $objectName, string $key): array
    {
        $records = [];
        foreach ($this->records->each($objectName) as $record) {
            $value = $record->values[$key] ?? null;
            if (\is_scalar($value) && '' !== trim((string) $value)) {
                $records[trim((string) $value)] = $record;
            }
        }

        return $records;
    }

    /**
     * @param array<string, string|null> $fields the fields compared: the name each had when the
     *                                           record was written => its name now, null when gone
     */
    public static function fingerprint(RecordOutput $record, array $fields): string
    {
        $values = [];
        foreach ($fields as $was => $now) {
            $values[$was] = null === $now ? null : self::normalize($record->values[$now] ?? null);
        }
        ksort($values);

        return hash('sha256', json_encode($values, \JSON_THROW_ON_ERROR));
    }

    /**
     * One value of a record, printed.
     */
    public static function ofValue(mixed $value): string
    {
        return substr(hash('sha256', json_encode(self::normalize($value), \JSON_THROW_ON_ERROR)), 0, 16);
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }
        if (\is_array($value)) {
            // The links of a many-to-many field, the files of a list: a set.
            $items = array_map(self::normalize(...), $value);
            sort($items);

            return $items;
        }

        return $value;
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \LogicException('A value the checker requires is missing.');
    }
}
