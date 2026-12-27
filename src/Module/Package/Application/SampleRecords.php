<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\Package\Application\Upgrade\SeedFingerprints;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\WholeRecordsInterface;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\SeedRecords;

/**
 * The sample records of a package: examples, written only if asked for, which no upgrade touches.
 * The installation keeps which records they are, by id, with a print of each value as written:
 * a record changed since is told from one that was not. The prints go by the fields' ids and leave
 * the computed fields out, so that neither a rename, nor a field added or archived, nor another
 * record in a rollup makes a sample look changed.
 */
final class SampleRecords
{
    private const array COMPUTED = ['formula', 'rollup'];

    public function __construct(
        private readonly SeedRecords $seedRecords,
        private readonly WholeRecordsInterface $records,
    ) {
    }

    /**
     * @return list<Document>
     */
    public static function seeds(Package $package): array
    {
        return array_values(array_filter($package->documentsOf(DocumentKind::Seed), SeedRecords::isSample(...)));
    }

    /**
     * The seeds of the records the package needs, always written.
     *
     * @return list<Document>
     */
    public static function neededSeeds(Package $package): array
    {
        return array_values(array_filter($package->documentsOf(DocumentKind::Seed), static fn (Document $seed): bool => !SeedRecords::isSample($seed)));
    }

    /**
     * How many samples the package has, loaded or not.
     */
    public function count(Package $package): int
    {
        return array_sum(array_map(fn (Document $seed): int => \count($this->seedRecords->of($package, $seed)), self::seeds($package)));
    }

    /**
     * What the installation keeps of the samples just written.
     *
     * @param Package                              $owned what the instance holds of the package (PackageExporter::ownedState())
     * @param array<string, array<string, string>> $ids   object id => key => id of the record
     *
     * @return array<string, array<string, array{id: string, prints: array<string, string>}>> by object id and key
     */
    public function remember(Package $owned, array $ids): array
    {
        $samples = [];
        foreach ($ids as $objectId => $keys) {
            $object = SeedNames::object($owned, $objectId);
            $name = $object?->spec['name'] ?? null;
            if (null === $object || !\is_string($name)) {
                throw new \LogicException(\sprintf('Samples were written of "%s", which the package does not own here.', $objectId));
            }
            $fields = self::fields($object);
            foreach ($keys as $key => $id) {
                $record = $this->records->find($name, $id) ?? throw new \LogicException(\sprintf('The sample "%s" of "%s" was just written.', $key, $objectId));
                $samples[$objectId][(string) $key] = ['id' => $id, 'prints' => array_map(static fn (string $field): string => SeedFingerprints::ofValue($record->values[$field] ?? null), $fields)];
            }
        }

        return $samples;
    }

    /**
     * Whether a sample is as it was written, in the fields the package still has here.
     *
     * @param array<string, string> $prints field id => print of the value written
     * @param array<string, string> $fields field id => its name now
     */
    public static function isUnchanged(RecordOutput $record, array $prints, array $fields): bool
    {
        foreach (array_intersect_key($prints, $fields) as $id => $print) {
            if ($print !== SeedFingerprints::ofValue($record->values[$fields[$id]] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The fields a sample is compared by: those of the package, as they are here.
     *
     * @return array<string, string> field id => name, the computed ones left out
     */
    public static function fields(Document $object): array
    {
        $computed = [];
        foreach (\is_array($object->spec['fields'] ?? null) ? $object->spec['fields'] : [] as $field) {
            if (\is_array($field) && \is_string($field['id'] ?? null) && \in_array($field['type'] ?? null, self::COMPUTED, true)) {
                $computed[$field['id']] = true;
            }
        }

        return array_diff_key(array_flip(SeedNames::ids($object)), $computed);
    }
}
