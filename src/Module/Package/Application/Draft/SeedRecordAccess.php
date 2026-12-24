<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Draft;

use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\SeedNames;
use App\Module\Record\Contract\FieldAccessInterface;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\InvalidPackage;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\SeedRecords;

/**
 * Whether whoever asks may be told of the records a package's seeds are about: their values, in
 * an export, or which of them are here, changed or gone, in an upgrade's preview. Every record
 * of the object, with no condition, since neither looks at the rows one by one; and each field
 * the seeds fill, or a migration step copies.
 */
final readonly class SeedRecordAccess
{
    public function __construct(
        private RecordPoliciesInterface $policies,
        private FieldAccessInterface $fields,
        private MetadataRegistryInterface $metadata,
        private SeedRecords $records,
    ) {
    }

    /**
     * @param Package $mine what the instance holds of the package: an object it has not holds no
     *                      record to tell of
     *
     * @return list<string> why not; none when they may
     *
     * @throws InvalidPackage a seed that does not read
     */
    public function refusals(Package $package, Package $mine): array
    {
        $refusals = [];
        foreach ($package->documentsOf(DocumentKind::Seed) as $seed) {
            $object = SeedNames::object($mine, $seed->spec['object'] ?? null);
            $name = $object?->spec['name'] ?? null;
            if (null === $object || !\is_string($name)) {
                continue;
            }
            $used = array_fill_keys(array_filter([$seed->spec['key'] ?? null], is_string(...)), true);
            foreach ($this->records->of($package, $seed) as $record) {
                $used += array_fill_keys(array_keys($record), true);
            }
            $here = SeedNames::row($used, SeedNames::between(SeedNames::object($package, $object->id), $object));
            $refusals[] = $this->refusal($name, array_keys($here), $seed->path);
        }
        foreach (self::copied($package) as $id) {
            foreach ($mine->documentsOf(DocumentKind::Object) as $object) {
                $field = array_flip(SeedNames::ids($object))[$id] ?? null;
                $name = $object->spec['name'] ?? null;
                if (null !== $field && \is_string($name)) {
                    $refusals[] = $this->refusal($name, [$field], 'spec.migrations');
                }
            }
        }

        return array_values(array_unique(array_filter($refusals, is_string(...))));
    }

    /**
     * @param list<string> $fields
     */
    private function refusal(string $objectName, array $fields, string $where): ?string
    {
        if (!$this->policies->holdsUnconditionally($objectName, RecordAction::Read)) {
            return \sprintf('The package holds records of "%s" (%s), which you may not read, or not all of them.', $objectName, $where);
        }
        $object = $this->metadata->getObject($objectName);
        foreach ($fields as $field) {
            if ($object->hasField($field) && !$this->fields->canRead($object, $object->field($field))) {
                return \sprintf('The package holds records of "%s" (%s) with their "%s", which you may not read.', $objectName, $where, $field);
            }
        }

        return null;
    }

    /**
     * @return list<string> the fields its migration steps copy between, by id
     */
    private static function copied(Package $package): array
    {
        $ids = [];
        $migrations = $package->manifest->spec['migrations'] ?? null;
        foreach (\is_array($migrations) ? $migrations : [] as $steps) {
            foreach (\is_array($steps) ? $steps : [] as $step) {
                foreach (['from', 'to'] as $end) {
                    if (\is_array($step) && \is_string($step[$end] ?? null)) {
                        $ids[] = $step[$end];
                    }
                }
            }
        }

        return $ids;
    }
}
