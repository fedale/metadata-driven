<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\Versions\ItemState;
use Fedale\PackageFormat\Versions\ItemStates;

/**
 * The base an upgrade leaves for the next one: the new version, item by item, never what the
 * user changed. A hand change taken for the package's would look untouched to the next upgrade,
 * which would overwrite it without a word.
 *
 * - An item the upgrade applied, or the user left as the package had it: as the instance holds
 *   it now, since the app may store it a little differently than written (see Snapshot).
 * - An item the user changed and the new version did not: as the base had it.
 * - An item both changed, the user's kept: as the new version writes it. The same choice is not
 *   asked again until a version changes the item again.
 *
 * What the new version no longer has is left out, kept here or not.
 */
final class NextBase
{
    public function __construct(
        private readonly ItemStates $states,
        private readonly FieldTypeCatalog $fieldTypes,
    ) {
    }

    /**
     * @param Package      $base    the version installed
     * @param Package      $theirs  the new version
     * @param Package      $mine    what the instance held before the upgrade
     * @param list<Change> $applied the changes made
     * @param Package      $owned   what the instance holds after it
     */
    public function of(Package $base, Package $theirs, Package $mine, array $applied, Package $owned): Package
    {
        $states = $this->pick($this->states->of($base), $this->states->of($theirs), $this->states->of($mine), $applied, $this->states->of($owned));

        $documents = [];
        foreach ($theirs->documents as $document) {
            $picked = match ($document->kind) {
                DocumentKind::Object => self::object($document, $states),
                DocumentKind::View, DocumentKind::Form, DocumentKind::Workflow, DocumentKind::Role, DocumentKind::Dashboard, DocumentKind::Block => ($states[strtolower($document->kind->value).':'.$document->id] ?? null)?->document,
                DocumentKind::Navigation => self::navigation($document, $states),
                // The translations follow, their keys naming the items; the seeds come with the
                // snapshot.
                default => null,
            };
            if (null !== $picked) {
                $documents[] = new Document($picked->kind, $picked->id, $picked->spec, $document->path);
            }
        }

        $names = new CurrentNames($this->fieldTypes);
        $names->learn(new Package($theirs->manifest, $documents));
        foreach ($theirs->documentsOf(DocumentKind::Translations) as $document) {
            $documents[] = self::translations($document, $states, $names);
        }

        return new Package($theirs->manifest, $documents);
    }

    /**
     * @param array<string, ItemState> $base
     * @param array<string, ItemState> $theirs
     * @param array<string, ItemState> $mine
     * @param list<Change>             $applied
     * @param array<string, ItemState> $owned
     *
     * @return array<string, ItemState>
     */
    private function pick(array $base, array $theirs, array $mine, array $applied, array $owned): array
    {
        $done = [];
        foreach ($applied as $change) {
            $done[$change->key()] = true;
        }
        $picked = [];
        foreach ($theirs as $key => $new) {
            $old = $base[$key] ?? null;
            $here = $mine[$key] ?? null;
            $unchanged = null !== $old && $old->equals($new);
            $state = match (true) {
                // Null when the instance has no place for it (a language not enabled): the next
                // upgrade tries again.
                isset($done[$key]), $new->equals($here), $unchanged && $old->equals($here) => $owned[$key] ?? null,
                $unchanged => $old,
                default => $new,
            };
            if (null !== $state) {
                $picked[$key] = $state;
            }
        }

        return $picked;
    }

    /**
     * The object's own properties from one state, each field from its own.
     *
     * @param array<string, ItemState> $states
     */
    private static function object(Document $object, array $states): ?Document
    {
        $own = $states['object:'.$object->id] ?? null;
        if (null === $own) {
            return null;
        }
        $fields = [];
        foreach (self::entries($object, 'fields') as $id => $field) {
            $state = $states['field:'.$id] ?? null;
            if (null !== $state) {
                $fields[] = self::entries($state->document, 'fields')[$id] ?? $field;
            }
        }

        return new Document($object->kind, $object->id, ['fields' => $fields] + $own->document->spec, $object->path);
    }

    /**
     * @param array<string, ItemState> $states
     */
    private static function navigation(Document $navigation, array $states): Document
    {
        $sections = [];
        foreach (self::entries($navigation, 'sections') as $id => $section) {
            $state = $states['section:'.$id] ?? null;
            if (null !== $state) {
                $sections[] = self::entries($state->document, 'sections')[$id] ?? $section;
            }
        }
        $hidden = ($states['hidden:navigation'] ?? null)?->value;

        return new Document($navigation->kind, $navigation->id, ['sections' => $sections, 'hidden' => $hidden ?? []] + $navigation->spec, $navigation->path);
    }

    /**
     * The texts of a language, their keys naming the items as the base does.
     *
     * @param array<string, ItemState> $states
     */
    private static function translations(Document $document, array $states, CurrentNames $names): Document
    {
        $locale = $document->spec['locale'] ?? null;
        $entries = [];
        foreach ($states as $state) {
            if ('translation' === $state->kind && \is_string($locale) && $state->extra['locale'] === $locale) {
                $entries[$names->translationKey(substr($state->id, \strlen($locale) + 1))] = $state->value;
            }
        }

        return new Document($document->kind, $document->id, ['entries' => $entries] + $document->spec, $document->path);
    }

    /**
     * @return array<string, array<mixed>> the fields or the sections of a document, by id
     */
    private static function entries(Document $document, string $list): array
    {
        $entries = [];
        foreach (\is_array($document->spec[$list] ?? null) ? $document->spec[$list] : [] as $entry) {
            if (\is_array($entry) && \is_string($entry['id'] ?? null)) {
                $entries[$entry['id']] = $entry;
            }
        }

        return $entries;
    }
}
