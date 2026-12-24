<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Draft;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\Upgrade\Change;
use App\Module\Package\Application\Upgrade\Snapshot;
use App\Module\Package\Application\Upgrade\UpgradePlan;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use App\Module\Record\Contract\FieldAccessInterface;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentCodec;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Format;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\SeedRecords;
use Fedale\PackageFormat\Versions\ItemStates;

/**
 * A package installed from a draft, written back as a draft: the start of its next version.
 *
 * Its items are what the workspace holds of them now (PackageExporter::ownedState()), so that
 * a change is made on what the person sees, their own changes included; its manifest and its
 * seeds, as installed: the records of a package, never those of the workspace. Nothing is
 * recorded but the draft.
 *
 * Only a package that came from a draft: one of an index or a directory has an author, whose
 * next version a local one of the same name would collide with.
 */
final readonly class InstalledPackageDrafts
{
    public function __construct(
        private PackageDrafts $drafts,
        private PackageInstallationRepository $installations,
        private PackageItemRepository $items,
        private PackageExporter $exporter,
        private MetadataRegistryInterface $metadata,
        private ItemStates $states,
        private DocumentCodec $codec,
        private AccessCheckerInterface $access,
        private FieldAccessInterface $fields,
    ) {
    }

    /**
     * @param bool $replace whether a draft of that name the owner already has is replaced
     *
     * @throws DraftRefused
     */
    public function export(string $owner, string $name, bool $replace): ExportedDraft
    {
        $installation = $this->installations->findByName($name) ?? throw new DraftRefused(\sprintf('No package "%s" is installed: describe_platform names those that are.', $name));
        if (!str_starts_with($installation->getSource(), PackageDrafts::SOURCE)) {
            throw new DraftRefused(\sprintf('"%s" was not installed from a draft: its next versions are its author\'s, and one made here would collide with them. Add to the workspace in place, or write another package that requires it.', $name));
        }
        $existing = $this->drafts->find($owner, $name);
        if (null !== $existing && !$replace) {
            throw new DraftRefused(\sprintf('You already have a draft "%s", which this would replace: read it with get_draft, or call again with replace: true once the person agrees to lose it.', $name));
        }

        $base = Snapshot::toPackage($installation->getSnapshot());
        $mine = $this->exporter->ownedState($name);
        $documents = $mine->documents;
        $files = [];
        foreach ($base->documentsOf(DocumentKind::Seed) as $seed) {
            $document = $this->seed($seed, $base, $mine);
            if (null === $document) {
                continue;
            }
            // Written in a CSV file when it was installed: again, its values being texts.
            $installed = $installation->getSnapshot()[$seed->path] ?? null;
            $source = \is_array($installed) && \is_array($installed['spec'] ?? null) ? $installed['spec']['source'] ?? null : null;
            if (\is_string($source)) {
                $files[$source] = self::csv($document);
                $document = new Document($document->kind, $document->id, ['source' => $source] + array_diff_key($document->spec, ['records' => true]), $document->path);
            }
            $documents[] = $document;
        }
        $files[Format::MANIFEST] = $this->codec->encode(self::manifest($base->manifest, $documents));
        foreach ($documents as $document) {
            $files[$document->path] = $this->codec->encode($document);
        }

        return new ExportedDraft(
            $this->drafts->write($owner, $name, $files + array_fill_keys(array_keys($existing->files ?? []), null)),
            $installation->getVersion(),
            // The workspace as if it were the new version of an untouched install.
            array_map(static fn (Change $change) => $change->describe(), UpgradePlan::compute($this->states->of($base), $this->states->of($mine), $this->states->of($base))->changes),
            $this->leftOut($name),
        );
    }

    /**
     * A seed as installed, its columns named as the fields are now; null when its object is no
     * more. Its records are data: only for whoever may read them.
     *
     * @throws DraftRefused
     */
    private function seed(Document $seed, Package $base, Package $mine): ?Document
    {
        $objectId = $seed->spec['object'] ?? null;
        $object = self::object($mine, $objectId);
        $objectName = $object?->spec['name'] ?? null;
        if (null === $object || !\is_string($objectName)) {
            return null;
        }
        if (!$this->access->canRecords($objectName, RecordAction::Read)) {
            throw new DraftRefused(\sprintf('The package holds records of "%s" (%s), which you may not read.', $objectName, $seed->path));
        }
        $definition = $this->metadata->getObject($objectName);
        $now = array_flip(self::fieldIds($object));
        $names = [];
        foreach (self::fieldIds(self::object($base, $objectId)) as $was => $id) {
            // A field archived since: its values go with it.
            $names[$was] = $now[$id] ?? null;
        }
        $records = [];
        foreach (\is_array($seed->spec['records'] ?? null) ? $seed->spec['records'] : [] as $record) {
            $renamed = [];
            foreach (\is_array($record) ? $record : [] as $field => $value) {
                $field = \array_key_exists($field, $names) ? $names[$field] : (string) $field;
                if (null === $field) {
                    continue;
                }
                if ($definition->hasField($field) && !$this->fields->canRead($definition, $definition->field($field))) {
                    throw new DraftRefused(\sprintf('The package holds records of "%s" (%s) with their "%s", which you may not read.', $objectName, $seed->path, $field));
                }
                $renamed[$field] = $value;
            }
            $records[] = $renamed;
        }
        $key = \is_string($seed->spec['key'] ?? null) ? $seed->spec['key'] : '';

        return new Document($seed->kind, $seed->id, ['object' => $objectId, 'key' => $names[$key] ?? $key] + ['records' => $records] + $seed->spec, $seed->path);
    }

    private static function csv(Document $seed): string
    {
        $key = \is_string($seed->spec['key'] ?? null) ? $seed->spec['key'] : '';
        $header = [$key => true];
        $records = [];
        foreach (\is_array($seed->spec['records'] ?? null) ? $seed->spec['records'] : [] as $record) {
            $row = [];
            foreach (\is_array($record) ? $record : [] as $field => $value) {
                $header[(string) $field] = true;
                $row[(string) $field] = \is_scalar($value) ? (string) $value : null;
            }
            $records[] = $row;
        }

        return SeedRecords::toCsv(array_map(strval(...), array_keys($header)), $records);
    }

    /**
     * The manifest as installed, reading every directory the draft has a document in: one the
     * workspace added (a translation) may be in none of its resources.
     *
     * @param list<Document> $documents
     */
    private static function manifest(Document $manifest, array $documents): Document
    {
        $resources = array_values(array_filter(\is_array($manifest->spec['resources'] ?? null) ? $manifest->spec['resources'] : [], is_string(...)));
        foreach ($documents as $document) {
            if ([] === array_filter($resources, static fn (string $pattern): bool => fnmatch($pattern, $document->path, \FNM_PATHNAME))) {
                $resources[] = $document->kind->directory().'/*.yaml';
            }
        }
        $spec = ['resources' => $resources] + $manifest->spec;
        // The database gave its keys an order of its own.
        $spec = array_replace(array_intersect_key(array_flip(['version', 'label', 'description', 'license', 'requires', 'resources', 'migrations']), $spec), $spec);

        return new Document($manifest->kind, $manifest->id, $spec, Format::MANIFEST);
    }

    /**
     * @return list<string>
     */
    private function leftOut(string $package): array
    {
        $owned = [];
        foreach ($this->items->itemsOf($package) as $item) {
            $owned[$item->getKind()->value][$item->getLocalId()] = true;
        }
        $leftOut = [];
        foreach ($this->metadata->allObjects() as $object) {
            if (!isset($owned[ItemKind::Object->value][$object->id])) {
                continue;
            }
            foreach ($object->fields as $field) {
                if (!$field->isSystem && !isset($owned[ItemKind::Field->value][$field->id])) {
                    $leftOut[] = $object->name.'.'.$field->name;
                }
            }
            foreach ($object->views as $view) {
                if (!isset($owned[ItemKind::View->value][$view->id])) {
                    $leftOut[] = \sprintf('%s.%s.%s', $object->name, $view->kind->value, $view->name);
                }
            }
        }

        return $leftOut;
    }

    private static function object(Package $package, mixed $id): ?Document
    {
        foreach ($package->documentsOf(DocumentKind::Object) as $object) {
            if ($object->id === $id) {
                return $object;
            }
        }

        return null;
    }

    /**
     * @return array<string, string> field name => id
     */
    private static function fieldIds(?Document $object): array
    {
        $fields = $object->spec['fields'] ?? null;
        $ids = [];
        foreach (\is_array($fields) ? $fields : [] as $field) {
            if (\is_array($field) && \is_string($field['name'] ?? null) && \is_string($field['id'] ?? null)) {
                $ids[$field['name']] = $field['id'];
            }
        }

        return $ids;
    }
}
