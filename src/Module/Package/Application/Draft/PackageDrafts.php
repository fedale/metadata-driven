<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Draft;

use App\Module\Package\Application\InstallReport;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\RequiredPackages;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Application\Upgrade\Resolution;
use App\Module\Package\Application\Upgrade\Snapshot;
use App\Module\Package\Application\Upgrade\Strategy;
use App\Module\Package\Application\Upgrade\TrialReads;
use App\Module\Package\Application\Upgrade\UpgradePreview;
use App\Module\Package\Application\Upgrade\UpgradeReport;
use App\Module\Package\Domain\Draft\PackageDraft;
use App\Module\Package\Domain\Draft\PackageDraftStorage;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Shared\Message\Message;
use Fedale\PackageFormat\DocumentCodec;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Format;
use Fedale\PackageFormat\InvalidPackage;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\PackageChecker;
use Fedale\PackageFormat\Problem;
use Fedale\PackageFormat\StringFile;
use Fedale\PackageFormat\Text;
use Symfony\Component\Uid\Uuid;

/**
 * The drafts of packages an assistant writes through the MCP server (phase 3 of
 * docs/internal/mcp-plan.md): files written one or several at a time, the package read from them
 * in memory, checked as metadata:package:validate checks a directory, tried as
 * metadata:package:install --dry-run, installed. Each its owner's: a member, or an API key.
 */
final readonly class PackageDrafts
{
    public const int MAX_FILES = 200;
    public const int MAX_FILE_BYTES = 262144;
    public const int MAX_DRAFT_BYTES = 2097152;
    public const int MAX_DRAFTS = 20;

    /** How an installation's source says it came from a draft. */
    public const string SOURCE = 'draft ';

    private const string NAME = '~^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$~';

    /** A document in a directory, or a seed's CSV file: no deeper path, no "..". */
    private const string PATH = '~^[a-z0-9_-]+/[a-z0-9_-][a-z0-9_.-]*\.(yaml|csv)$~';

    public function __construct(
        private PackageDraftStorage $storage,
        private DocumentCodec $codec,
        private PackageChecker $checker,
        private RequiredPackages $required,
        private PackageInstaller $installer,
        private PackageUpgrader $upgrader,
        private PackageInstallationRepository $installations,
        private PackageExporter $exporter,
        private SeedRecordAccess $access,
        private TrialReads $trialReads,
        private UpgradeRights $rights,
    ) {
    }

    /**
     * @return list<PackageDraft>
     */
    public function owned(string $owner): array
    {
        return $this->storage->owned($owner);
    }

    public function find(string $owner, string $name): ?PackageDraft
    {
        return $this->storage->find($owner, $name);
    }

    /**
     * Writes files of the draft, made if it does not exist: each path given its content, or
     * removed when its content is null.
     *
     * @param array<string, string|null> $changes
     *
     * @throws DraftRefused
     */
    public function write(string $owner, string $name, array $changes): PackageDraft
    {
        if (1 !== preg_match(self::NAME, $name)) {
            throw new DraftRefused(\sprintf('"%s" is no package name: vendor/name, lowercase letters, digits and hyphens (acme/crm).', $name));
        }
        $now = new \DateTimeImmutable();
        $draft = $this->storage->find($owner, $name);
        if (null === $draft) {
            if (\count($this->storage->owned($owner)) >= self::MAX_DRAFTS) {
                throw new DraftRefused(\sprintf('At most %d drafts: delete one first.', self::MAX_DRAFTS));
            }
            $draft = new PackageDraft(Uuid::v7()->toRfc4122(), $owner, $name, [], $now, $now);
        }
        $files = $draft->files;
        foreach ($changes as $path => $content) {
            if (Format::MANIFEST !== $path && 1 !== preg_match(self::PATH, $path)) {
                throw new DraftRefused(\sprintf('"%s" is no path of a package\'s file: package.yaml, or a directory and a file, as objects/deal.yaml or seeds/companies.csv.', $path));
            }
            if (null === $content) {
                unset($files[$path]);
                continue;
            }
            if (\strlen($content) > self::MAX_FILE_BYTES) {
                throw new DraftRefused(\sprintf('"%s" is over %d KB.', $path, self::MAX_FILE_BYTES / 1024));
            }
            $files[$path] = $content;
        }
        if (\count($files) > self::MAX_FILES) {
            throw new DraftRefused(\sprintf('A draft holds %d files at most.', self::MAX_FILES));
        }
        $draft = $draft->with($files, $now);
        if ($draft->size() > self::MAX_DRAFT_BYTES) {
            throw new DraftRefused(\sprintf('A draft holds %d MB at most.', self::MAX_DRAFT_BYTES / 1048576));
        }
        $this->storage->save($draft);

        return $draft;
    }

    public function delete(string $owner, string $name): bool
    {
        return $this->storage->delete($owner, $name);
    }

    public function forget(string $owner): void
    {
        $this->storage->forget($owner);
    }

    /**
     * What keeps the draft from being a package that follows the format, each problem naming its
     * file and where in it; none: it may be tried (preview()).
     *
     * @return list<string>
     */
    public function problems(PackageDraft $draft): array
    {
        try {
            $package = $this->package($draft);
        } catch (InvalidPackage $e) {
            return array_map(strval(...), $e->problems);
        }

        return array_map(strval(...), $this->checker->check($package, $this->required->installed($package)));
    }

    /**
     * The install, rolled back: what it would create.
     *
     * @throws InvalidPackage
     * @throws InstallRefused
     */
    public function preview(PackageDraft $draft): InstallReport
    {
        return $this->installer->install($this->tried($draft), self::source($draft), true);
    }

    /**
     * @param bool $samples whether to load its sample records too
     *
     * @throws InvalidPackage
     * @throws InstallRefused
     */
    public function install(PackageDraft $draft, bool $samples = false): InstallReport
    {
        return $this->installer->install($this->tried($draft), self::source($draft), samples: $samples);
    }

    /**
     * What the draft would change in the installed package of its name. The plan first; then,
     * with nothing to choose and nothing refused, the whole upgrade, rolled back: the
     * application's own rules only show as it goes.
     *
     * @throws InvalidPackage
     */
    public function previewUpgrade(PackageDraft $draft): UpgradePreview
    {
        $package = $this->package($draft);
        $preview = $this->planned($package, new Resolution());
        if ([] !== $preview->conflicts || [] !== $preview->refusals) {
            return $preview;
        }
        try {
            $this->upgrader->upgrade($package, self::source($draft), dryRun: true);
        } catch (UpgradeRefused $e) {
            return new UpgradePreview($preview->name, $preview->from, $preview->to, $preview->changes, [], $e->reasons);
        }

        return $preview;
    }

    /**
     * Upgrades the installed package of the draft's name to it, all or nothing.
     *
     * @param array<string, Strategy> $choices who wins each conflict, by its key (ConflictView)
     *
     * @throws InvalidPackage
     * @throws UpgradeRefused nothing was changed; its conflicts, those without a choice
     */
    public function upgrade(PackageDraft $draft, array $choices): UpgradeReport
    {
        $package = $this->package($draft);
        $resolution = new Resolution(items: $choices);
        $preview = $this->planned($package, $resolution);
        if ([] !== $preview->refusals) {
            throw new UpgradeRefused($preview->refusals);
        }
        $conflicts = [];
        foreach ($preview->conflicts as $conflict) {
            $conflicts[$conflict->key] = $conflict->description;
        }
        $unknown = array_diff_key($choices, $conflicts);
        if ([] !== $unknown) {
            throw new UpgradeRefused(array_map(static fn (string|int $item): string => \sprintf('"%s" is no conflict of this upgrade: preview_upgrade names them.', $item), array_keys($unknown)));
        }
        $undecided = array_diff_key($conflicts, $choices);
        if ([] !== $undecided) {
            throw UpgradeRefused::conflicts(array_map(static fn (string $item, string|Message $what): string => \sprintf('"%s" (%s).', $item, $what), array_keys($undecided), $undecided));
        }

        return $this->upgrader->upgrade($package, self::source($draft), $resolution);
    }

    /**
     * The plan, refused when it would tell of records whoever asks may not read, or do what they
     * may not.
     */
    private function planned(Package $package, Resolution $resolution): UpgradePreview
    {
        $installation = $this->installations->findByName($package->name());
        if (null === $installation) {
            return $this->upgrader->preview($package, $resolution);
        }
        if (!str_starts_with($installation->getSource(), self::SOURCE)) {
            return new UpgradePreview($package->name(), $installation->getVersion(), $package->version(), [], [], [\sprintf('"%s" was not installed from a draft: its next versions are its author\'s.', $package->name())]);
        }
        // The plan tells which records of its seeds are here: to whoever may read them.
        $mine = $this->exporter->ownedState($package->name());
        $refusals = [...$this->access->refusals($package, $mine), ...$this->access->refusals(Snapshot::toPackage($installation->getSnapshot()), $mine)];
        if ([] !== $refusals) {
            return new UpgradePreview($package->name(), $installation->getVersion(), $package->version(), [], [], array_values(array_unique($refusals)));
        }
        $preview = $this->upgrader->preview($package, $resolution);
        if ([] !== $preview->refusals) {
            return $preview;
        }
        $required = $this->required->items(array_map(static fn (Package $requirement): string => $requirement->name(), $this->required->installed($package)));

        return new UpgradePreview($preview->name, $preview->from, $preview->to, $preview->changes, $preview->conflicts, [
            ...$this->access->trialRefusals($preview->reads),
            ...$this->rights->refusals($preview->planned, $preview->writes, $package, $mine, $required),
        ], samples: $preview->samples);
    }

    /**
     * The package the draft's files make, read as from a directory: the manifest, then each
     * document its resources match; the CSV files as data files the seeds read.
     *
     * @throws InvalidPackage
     */
    public function package(PackageDraft $draft): Package
    {
        $manifestContent = $draft->files[Format::MANIFEST] ?? null;
        if (null === $manifestContent) {
            throw new InvalidPackage([new Problem(Format::MANIFEST, '', new Text('no_manifest', 'No manifest: write package.yaml first.'))]);
        }
        $manifest = $this->codec->decode($manifestContent, Format::MANIFEST);
        if (DocumentKind::Package !== $manifest->kind) {
            throw new InvalidPackage([new Problem(Format::MANIFEST, 'kind', new Text('manifest_kind', 'The manifest is of kind Package.'))]);
        }
        $problems = [];
        if ($manifest->id !== $draft->name) {
            $problems[] = new Problem(Format::MANIFEST, 'id', \sprintf('The manifest\'s id is the draft\'s name, "%s".', $draft->name));
        }
        $resources = \is_array($manifest->spec['resources'] ?? null) ? array_values(array_filter($manifest->spec['resources'], is_string(...))) : [];
        $documents = $files = [];
        foreach ($draft->files as $path => $content) {
            if (Format::MANIFEST === $path) {
                continue;
            }
            if (str_ends_with($path, '.csv')) {
                $files[$path] = new StringFile($content);
                continue;
            }
            if ([] === array_filter($resources, static fn (string $pattern): bool => fnmatch($pattern, $path, \FNM_PATHNAME))) {
                $problems[] = new Problem($path, '', 'No pattern of the manifest\'s spec.resources matches this file: add its directory (as "objects/*.yaml"), or it is not read.');
                continue;
            }
            try {
                $documents[] = $this->codec->decode($content, $path);
            } catch (InvalidPackage $e) {
                $problems = [...$problems, ...$e->problems];
            }
        }
        if ([] !== $problems) {
            throw new InvalidPackage($problems);
        }

        return new Package($manifest, $documents, null, $files);
    }

    /**
     * The draft, to install: refused before it is tried when what it finds would tell of records
     * whoever asks may not read. A draft that is not valid is left to the installer to say so.
     *
     * @throws InvalidPackage
     * @throws InstallRefused
     */
    private function tried(PackageDraft $draft): Package
    {
        $package = $this->package($draft);
        $required = $this->required->installed($package);
        if (null !== $this->installations->findByName($package->name()) || [] !== $this->checker->check($package, $required)) {
            return $package;
        }
        $items = $this->required->items(array_map(static fn (Package $requirement): string => $requirement->name(), $required));
        $refusals = $this->access->trialRefusals($this->trialReads->ofInstall($package, $required, $items));
        if ([] !== $refusals) {
            throw InstallRefused::invalid($refusals);
        }

        return $package;
    }

    private static function source(PackageDraft $draft): string
    {
        return self::SOURCE.$draft->name;
    }
}
