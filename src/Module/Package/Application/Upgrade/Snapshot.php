<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

use App\Module\Package\Application\SeedNames;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Format;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\SeedRecords;

/**
 * What an installation records of its package: the base the next upgrade compares against.
 *
 * Its items are read back from the instance once installed (PackageExporter::ownedState()),
 * not taken from the package: the app may store an item a little differently than written
 * (a sanitized layout, settings with their defaults), and a base that is not exactly what the
 * instance held would look changed by the user when it was not. After an upgrade, but for those
 * the user changed (NextBase). The manifest and the seeds, with their records read, come from
 * the package.
 */
final class Snapshot
{
    /**
     * @param Package                              $items        the items kept: what the instance holds once installed, or NextBase
     * @param Package                              $package      the version installed, for its manifest and seeds
     * @param array<string, array<string, string>> $fingerprints seed path => key => fingerprint of the record written (SeedFingerprints)
     *
     * @return array<string, array{kind: string, id: string, spec: array<string, mixed>, records?: list<array<string, mixed>>, fingerprints?: array<string, string>}> by path
     */
    public static function of(Package $items, Package $package, SeedRecords $seedRecords, array $fingerprints = []): array
    {
        // The manifest under its v2 name, whatever the format the package was read from.
        $snapshot = [Format::MANIFEST => self::document($package->manifest)];
        foreach ($items->documents as $document) {
            $snapshot[$document->path] = self::document($document);
        }
        foreach ($package->documentsOf(DocumentKind::Seed) as $seed) {
            // Its fields under the names the objects above have them.
            $names = SeedNames::between(SeedNames::object($package, $seed->spec['object'] ?? null), SeedNames::object($items, $seed->spec['object'] ?? null));
            $key = $seed->spec['key'] ?? null;
            // A sample seed has no key: its records are named by one of their own.
            $named = new Document($seed->kind, $seed->id, (\is_string($key) ? ['key' => $names[$key] ?? $key] : []) + $seed->spec, $seed->path);
            $snapshot[$seed->path] = self::document($named) + [
                'records' => array_map(static fn (array $row): array => SeedNames::row($row, $names, keepGone: true), $seedRecords->of($package, $seed)),
                'fingerprints' => $fingerprints[$seed->path] ?? [],
            ];
        }

        return $snapshot;
    }

    /**
     * The installed version, as a package: its manifest and its documents.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function toPackage(array $snapshot): Package
    {
        $manifest = null;
        $documents = [];
        foreach ($snapshot as $path => $entry) {
            if (!\is_array($entry) || !\is_string($entry['kind'] ?? null) || !\is_string($entry['id'] ?? null)) {
                continue;
            }
            $kind = DocumentKind::from($entry['kind']);
            $spec = [];
            foreach (\is_array($entry['spec'] ?? null) ? $entry['spec'] : [] as $key => $value) {
                $spec[(string) $key] = $value;
            }
            // A seed's records as installed: inline, its CSV file being gone.
            if (DocumentKind::Seed === $kind && \is_array($entry['records'] ?? null)) {
                $spec = ['records' => $entry['records']] + array_diff_key($spec, ['source' => true]);
            }
            $document = new Document($kind, $entry['id'], $spec, (string) $path);
            if (DocumentKind::Package === $kind) {
                $manifest = $document;
            } else {
                $documents[] = $document;
            }
        }

        return new Package($manifest ?? throw new \LogicException('An installation records its manifest.'), $documents);
    }

    /**
     * How many sample records the installed version has, loaded or not.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function samples(array $snapshot): int
    {
        $count = 0;
        foreach ($snapshot as $entry) {
            if (\is_array($entry) && DocumentKind::Seed->value === ($entry['kind'] ?? null) && \is_array($entry['spec'] ?? null) && SeedRecords::SAMPLE === ($entry['spec']['mode'] ?? null)) {
                $count += \count(\is_array($entry['records'] ?? null) ? $entry['records'] : []);
            }
        }

        return $count;
    }

    /**
     * The packages the installed version requires, with their constraints, as its manifest
     * says: the snapshot keeps the manifest, so what a package requires needs no record of
     * its own.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, string> package name => constraint
     */
    public static function requires(array $snapshot): array
    {
        $manifest = $snapshot[Format::MANIFEST] ?? null;
        $spec = \is_array($manifest) && \is_array($manifest['spec'] ?? null) ? $manifest['spec'] : [];

        return self::requirementsOf(\is_array($spec['requires'] ?? null) ? $spec['requires'] : []);
    }

    /**
     * The packages a manifest's spec.requires names, the format left out.
     *
     * @param array<mixed> $requires
     *
     * @return array<string, string> package name => constraint
     */
    public static function requirementsOf(array $requires): array
    {
        $packages = [];
        foreach ($requires as $name => $constraint) {
            if ('format' !== (string) $name && \is_scalar($constraint)) {
                $packages[(string) $name] = (string) $constraint;
            }
        }

        return $packages;
    }

    /**
     * The fingerprints of the records a seed wrote, by key; none for an install that predates
     * them.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, string>
     */
    public static function fingerprints(array $snapshot, string $path): array
    {
        $entry = $snapshot[$path] ?? null;
        $fingerprints = [];
        foreach (\is_array($entry) && \is_array($entry['fingerprints'] ?? null) ? $entry['fingerprints'] : [] as $key => $fingerprint) {
            if (\is_string($fingerprint)) {
                $fingerprints[(string) $key] = $fingerprint;
            }
        }

        return $fingerprints;
    }

    /**
     * @return array{kind: string, id: string, spec: array<string, mixed>}
     */
    private static function document(Document $document): array
    {
        return ['kind' => $document->kind->value, 'id' => $document->id, 'spec' => $document->spec];
    }
}
