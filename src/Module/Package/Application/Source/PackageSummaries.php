<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Source;

use App\Module\Package\Application\SampleRecords;
use App\Module\Package\Application\Upgrade\Snapshot;
use App\Module\Package\Domain\Exception\PackageSourceFailed;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use Fedale\PackageFormat\Constraint;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\InvalidPackage;
use Fedale\PackageFormat\Package;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Says what the packages of the indexes are and hold. An index lists names, versions and
 * checksums only: the rest is in the archive, downloaded and checked as for an install, once.
 * Its summary is then kept: a version's archive never changes, its checksum says so.
 */
final class PackageSummaries
{
    /** Bump the version when the shape of PackageSummary changes. */
    private const string KEY = 'summary.v3.';
    private const int TTL = 30 * 86400;
    private const string README = 'README.md';
    private const int MAX_README_BYTES = 100_000;

    public function __construct(
        private readonly PackageLocator $locator,
        private readonly PackageSources $sources,
        private readonly PackageInstallationRepository $installations,
        #[Target('package.cache')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * The summary when it was read already; null when the archive must be downloaded for it.
     */
    public function known(LocatedPackage $located): ?PackageSummary
    {
        $summary = $this->cache->getItem(self::key($located))->get();

        return $summary instanceof PackageSummary ? $summary : null;
    }

    /**
     * @throws PackageSourceFailed
     * @throws InvalidPackage
     */
    public function of(LocatedPackage $located): PackageSummary
    {
        if (null !== ($known = $this->known($located))) {
            return $known;
        }
        $opened = $this->locator->download($located);
        try {
            $summary = self::summarize($opened->package);
        } finally {
            $this->locator->close($opened);
        }
        $this->cache->save($this->cache->getItem(self::key($located))->set($summary)->expiresAfter(self::TTL));

        return $summary;
    }

    /**
     * The packages an install of this one brings along: those it requires, and theirs, that are
     * not installed here. The install checks more (PackageLocator::openWithRequirements()).
     *
     * @return array<string, PackageSummary> by name
     *
     * @throws PackageSourceFailed
     * @throws InvalidPackage
     */
    public function missingRequirements(LocatedPackage $located, PackageSummary $summary): array
    {
        $missing = [];
        $queue = [[$located, $summary]];
        while (null !== ($next = array_shift($queue))) {
            foreach ($next[1]->requires as $name => $constraint) {
                if ($name === $summary->name || isset($missing[$name]) || null !== $this->installations->findByName($name)) {
                    continue;
                }
                if (\count($missing) >= PackageLocator::MAX_REQUIREMENTS) {
                    return $missing;
                }
                try {
                    $constraint = Constraint::parse($constraint);
                } catch (\InvalidArgumentException) {
                    // The install's check reports it, with the place in the manifest.
                    continue;
                }
                $required = $this->sources->locateFitting($name, $constraint, $next[0]->index);
                $missing[$name] = $this->of($required);
                $queue[] = [$required, $missing[$name]];
            }
        }

        return $missing;
    }

    /**
     * By the whole entry and the key it must be signed with, not the checksum alone: an entry
     * whose signature is not valid must not find what a valid one left.
     */
    private static function key(LocatedPackage $located): string
    {
        $entry = $located->entry;

        return self::KEY.hash('sha256', implode("\n", [$entry->name, $entry->version, $entry->sha256, $entry->signature ?? '', $located->publicKey ?? '']));
    }

    /**
     * @throws InvalidPackage
     */
    private static function summarize(Package $package): PackageSummary
    {
        $records = [];
        foreach (SampleRecords::neededSeeds($package) as $seed) {
            $object = self::text($seed->spec['object'] ?? null);
            $records[$object] = ($records[$object] ?? 0) + self::count($package, $seed);
        }

        $texts = [];
        foreach ($package->documentsOf(DocumentKind::Translations) as $document) {
            $texts[self::text($document->spec['locale'] ?? null)] = self::map($document->spec['entries'] ?? null);
        }
        ksort($texts);

        $objects = [];
        foreach ($package->documentsOf(DocumentKind::Object) as $document) {
            $name = self::text($document->spec['name'] ?? null);
            $labels = ['' => self::text($document->spec['plural'] ?? null, $name)];
            foreach ($texts as $locale => $entries) {
                if ('' !== ($label = self::text($entries['object.'.$name.'.plural'] ?? null))) {
                    $labels[(string) $locale] = $label;
                }
            }
            $objects[] = [
                'name' => $name,
                'labels' => $labels,
                'fields' => \count(self::map($document->spec['fields'] ?? null)),
                'records' => $records[$document->id] ?? 0,
            ];
        }

        $sections = [];
        foreach ($package->documentsOf(DocumentKind::Navigation) as $document) {
            foreach (self::map($document->spec['sections'] ?? null) as $section) {
                $sections[] = self::text(self::map($section)['label'] ?? null);
            }
        }

        $spec = $package->manifest->spec;

        return new PackageSummary(
            $package->name(),
            $package->version(),
            self::text($spec['label'] ?? null, $package->name()),
            trim(self::text($spec['description'] ?? null)),
            self::text($spec['license'] ?? null),
            Snapshot::requirementsOf(self::map($spec['requires'] ?? null)),
            $objects,
            array_sum($records),
            \count($package->documentsOf(DocumentKind::View)),
            self::labels($package, DocumentKind::Form),
            self::labels($package, DocumentKind::Dashboard),
            self::labels($package, DocumentKind::Workflow),
            self::labels($package, DocumentKind::Role),
            $sections,
            array_map(strval(...), array_keys($texts)),
            self::readme($package),
            array_sum(array_map(static fn (Document $seed): int => self::count($package, $seed), SampleRecords::seeds($package))),
            self::labels($package, DocumentKind::Block),
        );
    }

    /**
     * How many records a seed has. A CSV is read line by line, never held whole: some have
     * tens of thousands.
     */
    private static function count(Package $package, Document $seed): int
    {
        if (\is_array($seed->spec['records'] ?? null)) {
            return \count($seed->spec['records']);
        }
        $file = $package->open(self::text($seed->spec['source'] ?? null));
        if (null === $file) {
            return 0;
        }
        try {
            $lines = 0;
            // As SeedRecords reads it: no escape character, empty lines left out.
            while (false !== ($row = fgetcsv($file, null, ',', '"', ''))) {
                $lines += [null] === $row ? 0 : 1;
            }

            return max(0, $lines - 1);
        } finally {
            fclose($file);
        }
    }

    /**
     * What the user will see each document called: its label, or its name.
     *
     * @return list<string>
     */
    private static function labels(Package $package, DocumentKind $kind): array
    {
        return array_map(static function (Document $document): string {
            $label = $document->spec['label'] ?? self::map($document->spec['definition'] ?? null)['label'] ?? null;

            return self::text($label, self::text($document->spec['name'] ?? null));
        }, $package->documentsOf($kind));
    }

    private static function readme(Package $package): ?string
    {
        $file = $package->file(self::README);
        $text = null === $file ? false : file_get_contents($file, length: self::MAX_README_BYTES);

        // Cut at the limit, maybe inside a character.
        return false === $text || '' === trim($text) ? null : mb_scrub($text, 'UTF-8');
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    private static function text(mixed $value, string $default = ''): string
    {
        return \is_string($value) && '' !== $value ? $value : $default;
    }
}
