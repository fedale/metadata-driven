<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationSectionDto;
use App\Module\Metadata\Contract\Exception\NavigationRefused;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Model\PackageItem;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Format;

/**
 * A package's navigation in the workspace's: its sections created, brought to a new version and
 * read back as a Navigation document; its hidden objects.
 *
 * The workspace's navigation is the admin's too. What a package can say of a section (its name,
 * its label, its place among the package's sections, the package's objects, forms, grid
 * views and dashboards it lists, and those of the packages it requires) is compared and changed; an item an
 * admin added that no id names (a local object) stays where it is, after the package's. An item
 * an admin moved to a section of their own stays there. A section's place is relative to the
 * package's other sections: the sections of the workspace in between keep theirs.
 */
final class PackageNavigation
{
    private const array KINDS = [
        'object' => [ItemKind::Object, NavigationItemKind::Object],
        'form' => [ItemKind::Form, NavigationItemKind::Form],
        'view' => [ItemKind::View, NavigationItemKind::View],
        'dashboard' => [ItemKind::Dashboard, NavigationItemKind::Dashboard],
    ];

    public function __construct(
        private readonly WorkspaceNavigationInterface $navigation,
        private readonly PackageItemRepository $items,
    ) {
    }

    /**
     * The objects, forms, views and dashboards an item may open, by the id the package names them with:
     * those of the packages given (recorded), and those just created.
     *
     * @param list<string>      $packages
     * @param list<PackageItem> $created
     *
     * @return array<string, array<string, string>> kind (object, form, view, dashboard) => id => local id
     */
    public function targets(array $packages, array $created = []): array
    {
        $items = $created;
        foreach ($packages as $package) {
            $items = [...$items, ...$this->items->itemsOf($package)];
        }
        $targets = array_fill_keys(array_keys(self::KINDS), []);
        foreach ($items as $item) {
            foreach (self::KINDS as $key => [$kind]) {
                if ($item->getKind() === $kind) {
                    $targets[$key][$item->getItemId()] = $item->getLocalId();
                }
            }
        }

        return $targets;
    }

    /**
     * @return list<string> the names of the workspace's sections
     */
    public function names(): array
    {
        return array_map(static fn (NavigationSectionDto $section): string => $section->name, $this->navigation->sections());
    }

    /**
     * Creates the section, or brings it from what the instance holds ($mine) to the new version
     * ($theirs): its name, label and items. Its place comes after (place()).
     *
     * @param string|null                          $current the section's id here; null to create it
     * @param array<string, mixed>                 $mine    its item value (ItemStates); [] for a new one
     * @param array<string, mixed>                 $theirs
     * @param array<string, array<string, string>> $targets (targets())
     * @param list<string>                         $owned   the ids here of the package's sections, its own items' places
     *
     * @return string the section's id here
     *
     * @throws \App\Module\Metadata\Contract\Exception\MetadataException
     */
    public function save(?string $current, array $mine, array $theirs, array $targets, array $owned): string
    {
        $name = self::string($theirs['name'] ?? null);
        $label = self::string($theirs['label'] ?? null);
        if (null === $current) {
            $current = $this->navigation->createSection($name, $label);
        } else {
            $section = $this->section($current);
            if ($section->name !== $name) {
                $this->navigation->renameSection($current, $name);
            }
            if ($section->label !== $label) {
                $this->navigation->relabelSection($current, $label);
            }
        }
        $owned = [...$owned, $current];

        $wanted = [];
        foreach (self::list($theirs['items'] ?? null) as $item) {
            $target = self::target($item, $targets);
            if (null !== $target) {
                $wanted[] = $target;
            }
        }
        $position = 0;
        foreach ($wanted as [$kind, $id]) {
            [$at, $itemId] = $this->find($kind, $id);
            if (null === $at) {
                // What the instance no longer has is no item.
                try {
                    $itemId = $this->navigation->addItem($current, $kind, $id);
                } catch (NavigationRefused) {
                    continue;
                }
            } elseif (!\in_array($at, $owned, true)) {
                // In a section of the instance's: the admin's choice.
                continue;
            }
            $this->navigation->moveItem((string) $itemId, $current, $position++);
        }
        // What the instance held of the package's and the new version no longer lists.
        foreach (self::list($mine['items'] ?? null) as $item) {
            $target = self::target($item, $targets);
            if (null === $target || \in_array($target, $wanted, true)) {
                continue;
            }
            [$at, $itemId] = $this->find(...$target);
            if ($at === $current && null !== $itemId) {
                $this->navigation->removeItem($itemId);
            }
        }

        return $current;
    }

    /**
     * Puts the package's sections in the new version's order, in the places they hold among the
     * workspace's: a section of the instance's between two of them stays between them.
     *
     * @param list<string> $ordered the ids here of the package's sections, in the new version's order
     */
    public function place(array $ordered): void
    {
        $all = array_map(static fn (NavigationSectionDto $section): string => $section->id, $this->navigation->sections());
        $slots = array_keys(array_intersect($all, $ordered));
        $order = $all;
        foreach ($slots as $i => $slot) {
            $order[$slot] = $ordered[$i] ?? $order[$slot];
        }
        foreach ($order as $position => $id) {
            if ($all[$position] !== $id) {
                $this->navigation->moveSection($id, $position);
                $all = array_map(static fn (NavigationSectionDto $section): string => $section->id, $this->navigation->sections());
            }
        }
    }

    public function delete(string $id): void
    {
        $this->navigation->deleteSection($id);
    }

    /**
     * Hides the package's objects the new version hides, shows those it no longer does. One an
     * admin put in a section stays shown.
     *
     * @param list<string>                         $mine    the ids of the objects hidden here
     * @param list<string>                         $theirs
     * @param array<string, array<string, string>> $targets
     */
    public function hide(array $mine, array $theirs, array $targets): void
    {
        foreach (array_diff($mine, $theirs) as $object) {
            if (isset($targets['object'][$object])) {
                $this->navigation->hideObject($targets['object'][$object], false);
            }
        }
        foreach (array_diff($theirs, $mine) as $object) {
            if (isset($targets['object'][$object])) {
                try {
                    $this->navigation->hideObject($targets['object'][$object], true);
                } catch (NavigationRefused) {
                    // In a section: the admin's choice.
                }
            }
        }
    }

    /**
     * The package's sections and hidden objects as its Navigation document; null when it has
     * neither.
     *
     * @param array<string, string>                $sections the package's sections: id here => id
     * @param array<string, array<string, string>> $targets  (targets())
     * @param list<string>                         $objects  the ids of the package's own objects
     */
    public function document(string $package, array $sections, array $targets, array $objects): ?Document
    {
        $local = [];
        foreach ($targets as $kind => $ids) {
            $local[$kind] = array_flip($ids);
        }
        $written = [];
        foreach ($this->navigation->sections() as $section) {
            if (!isset($sections[$section->id])) {
                continue;
            }
            $items = [];
            foreach ($section->items as $item) {
                $id = $local[$item->kind->value][$item->targetId] ?? null;
                if (null !== $id) {
                    $items[] = [$item->kind->value => $id];
                }
            }
            $written[] = ['id' => $sections[$section->id], 'name' => $section->name, 'label' => $section->label, 'items' => $items];
        }
        $hidden = [];
        foreach ($this->navigation->hiddenObjects() as $object) {
            $id = $local['object'][$object] ?? null;
            if (null !== $id && \in_array($id, $objects, true)) {
                $hidden[] = $id;
            }
        }
        if ([] === $written && [] === $hidden) {
            return null;
        }
        $spec = ['sections' => $written];
        if ([] !== $hidden) {
            sort($hidden);
            $spec['hidden'] = $hidden;
        }
        $segments = explode('/', $package);

        return new Document(DocumentKind::Navigation, Format::idPrefix($package).'.navigation', $spec, \sprintf('navigation/%s.yaml', end($segments)));
    }

    /**
     * @return array{string|null, string|null} the section holding the item, and the item's id
     */
    private function find(NavigationItemKind $kind, string $target): array
    {
        foreach ($this->navigation->sections() as $section) {
            foreach ($section->items as $item) {
                if ($item->kind === $kind && $item->targetId === $target) {
                    return [$section->id, $item->id];
                }
            }
        }

        return [null, null];
    }

    private function section(string $id): NavigationSectionDto
    {
        foreach ($this->navigation->sections() as $section) {
            if ($section->id === $id) {
                return $section;
            }
        }

        throw NavigationRefused::noSection($id);
    }

    /**
     * An item of a package's section ({object: id}) as the kind and the id here.
     *
     * @param array<string, array<string, string>> $targets
     *
     * @return array{NavigationItemKind, string}|null
     */
    private static function target(mixed $item, array $targets): ?array
    {
        if (!\is_array($item)) {
            return null;
        }
        foreach (self::KINDS as $key => [, $kind]) {
            if (\is_string($item[$key] ?? null)) {
                $local = $targets[$key][$item[$key]] ?? null;

                return null === $local ? null : [$kind, $local];
            }
        }

        return null;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? array_values($value) : [];
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \LogicException('A value the schema requires is missing.');
    }
}
