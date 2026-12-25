<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Navigation;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemDto;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationSectionDto;
use App\Module\Metadata\Contract\Dto\TranslationKey;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Event\MetadataChanged;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\Exception\NavigationRefused;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\NavigationTargetsInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Metadata\Domain\Repository\NavigationRepository;
use App\Module\Metadata\Domain\Repository\TranslationRepository;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * The navigation as written: what the admin page edits and a package installs.
 *
 * An item points at its object, form, view or dashboard by id: a rename doesn't move it, and a deletion
 * takes it away (the database's foreign keys). An object archived stays in its section, shown
 * again once restored; the home page skips it meanwhile.
 */
#[AsAlias(WorkspaceNavigationInterface::class)]
final class WorkspaceNavigation implements WorkspaceNavigationInterface
{
    /** As a package's section names: lowercase words joined by underscores. */
    public const string NAME_PATTERN = '/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/';

    private const int MAX_NAME_LENGTH = 50;

    private const int MAX_LABEL_LENGTH = 100;

    public function __construct(
        private readonly NavigationRepository $navigation,
        private readonly MetadataRegistryInterface $metadata,
        private readonly TranslationRepository $translations,
        private readonly TransactionRunner $transactions,
        private readonly EventDispatcherInterface $events,
        /** @var iterable<NavigationTargetsInterface> */
        #[AutowireIterator('app.navigation_targets')]
        private readonly iterable $targets,
    ) {
    }

    public function sections(): array
    {
        $items = [];
        foreach ($this->navigation->items() as $item) {
            $items[$item['section']][] = new NavigationItemDto($item['id'], $item['kind'], $item['target']);
        }

        return array_map(
            static fn (array $section): NavigationSectionDto => new NavigationSectionDto($section['id'], $section['name'], $section['label'], $items[$section['id']] ?? []),
            $this->navigation->sections(),
        );
    }

    public function hiddenObjects(): array
    {
        return $this->navigation->hidden();
    }

    public function createSection(string $name, string $label): string
    {
        $nameError = $this->nameError($name, null);
        $errors = null === $nameError ? [] : ['name' => [$nameError]];
        $errors += self::labelErrors($label);
        if ([] !== $errors) {
            throw new MetadataInputInvalid($errors);
        }
        $id = Uuid::v7()->toRfc4122();
        $this->navigation->insertSection($id, $name, trim($label), \count($this->navigation->sections()));

        return $id;
    }

    public function relabelSection(string $id, string $label): void
    {
        $this->section($id);
        $errors = self::labelErrors($label);
        if ([] !== $errors) {
            throw new MetadataInputInvalid($errors);
        }
        $this->navigation->relabelSection($id, trim($label));
    }

    public function renameSection(string $id, string $name): void
    {
        $section = $this->section($id);
        if ($section['name'] === $name) {
            return;
        }
        $error = $this->nameError($name, $id);
        if (null !== $error) {
            throw new MetadataInputInvalid(['name' => [$error]]);
        }
        $this->transactions->run(function () use ($section, $name): void {
            $this->navigation->renameSection($section['id'], $name);
            $this->translations->moveKeysUnder([TranslationKey::navigation($section['name']) => TranslationKey::navigation($name)]);
        });
        $this->events->dispatch(new MetadataChanged(''));
    }

    public function moveSection(string $id, int $position): void
    {
        $this->section($id);
        $ids = array_values(array_filter(array_column($this->navigation->sections(), 'id'), static fn (string $other): bool => $other !== $id));
        array_splice($ids, max(0, min($position, \count($ids))), 0, [$id]);
        $this->navigation->orderSections($ids);
    }

    public function deleteSection(string $id): void
    {
        $section = $this->section($id);
        $this->transactions->run(function () use ($section): void {
            $this->navigation->deleteSection($section['id']);
            $this->navigation->orderSections(array_column($this->navigation->sections(), 'id'));
            // Its label's translations: another section of that name starts with none.
            $this->translations->removeKey(TranslationKey::navigation($section['name']));
        });
        $this->events->dispatch(new MetadataChanged(''));
    }

    public function addItem(string $sectionId, NavigationItemKind $kind, string $targetId): string
    {
        $this->section($sectionId);
        $what = $this->target($kind, $targetId);
        foreach ($this->sections() as $section) {
            foreach ($section->items as $item) {
                if ($item->kind === $kind && $item->targetId === $targetId) {
                    throw NavigationRefused::alreadyThere($what, $section->name);
                }
            }
        }
        if (NavigationItemKind::Object === $kind && \in_array($targetId, $this->navigation->hidden(), true)) {
            throw NavigationRefused::hidden($what);
        }
        $id = Uuid::v7()->toRfc4122();
        $count = \count(array_filter($this->navigation->items(), static fn (array $item): bool => $item['section'] === $sectionId));
        $this->navigation->insertItem($id, $sectionId, $kind, $targetId, $count);

        return $id;
    }

    public function moveItem(string $itemId, string $sectionId, int $position): void
    {
        $this->section($sectionId);
        $items = $this->navigation->items();
        $moved = array_values(array_filter($items, static fn (array $item): bool => $item['id'] === $itemId))[0] ?? throw NavigationRefused::noItem($itemId);
        $ids = array_values(array_map(
            static fn (array $item): string => $item['id'],
            array_filter($items, static fn (array $item): bool => $item['section'] === $sectionId && $item['id'] !== $itemId),
        ));
        array_splice($ids, max(0, min($position, \count($ids))), 0, [$itemId]);
        $this->transactions->run(function () use ($sectionId, $ids, $moved, $items): void {
            $this->navigation->orderItems($sectionId, $ids);
            if ($moved['section'] !== $sectionId) {
                // The section it left, without a gap.
                $this->navigation->orderItems($moved['section'], array_values(array_map(
                    static fn (array $item): string => $item['id'],
                    array_filter($items, static fn (array $item): bool => $item['section'] === $moved['section'] && $item['id'] !== $moved['id']),
                )));
            }
        });
    }

    public function removeItem(string $itemId): void
    {
        $items = $this->navigation->items();
        $removed = array_values(array_filter($items, static fn (array $item): bool => $item['id'] === $itemId))[0] ?? throw NavigationRefused::noItem($itemId);
        $this->transactions->run(function () use ($removed, $items): void {
            $this->navigation->deleteItem($removed['id']);
            $this->navigation->orderItems($removed['section'], array_values(array_map(
                static fn (array $item): string => $item['id'],
                array_filter($items, static fn (array $item): bool => $item['section'] === $removed['section'] && $item['id'] !== $removed['id']),
            )));
        });
    }

    public function hideObject(string $objectId, bool $hidden): void
    {
        $what = $this->target(NavigationItemKind::Object, $objectId);
        if ($hidden) {
            foreach ($this->sections() as $section) {
                foreach ($section->items as $item) {
                    if (NavigationItemKind::Object === $item->kind && $item->targetId === $objectId) {
                        throw NavigationRefused::inASection($what, $section->name);
                    }
                }
            }
        }
        $this->navigation->hide($objectId, $hidden);
    }

    /**
     * @return array{id: string, name: string, label: string}
     */
    private function section(string $id): array
    {
        foreach ($this->navigation->sections() as $section) {
            if ($section['id'] === $id) {
                return $section;
            }
        }

        throw NavigationRefused::noSection($id);
    }

    /**
     * What the item opens, by name: "product", "catalogue", "product/main", a dashboard's; archived objects
     * included, as an admin may still arrange them.
     */
    private function target(NavigationItemKind $kind, string $id): string
    {
        foreach ($this->targets as $targets) {
            if ($kind === $targets->kind()) {
                return $targets->names()[$id] ?? throw NavigationRefused::noTarget($kind->value, $id);
            }
        }
        if (NavigationItemKind::Form === $kind) {
            foreach ($this->metadata->allForms() as $form) {
                if ($form->id === $id) {
                    return $form->name;
                }
            }
            throw NavigationRefused::noTarget($kind->value, $id);
        }
        foreach ($this->metadata->allObjects() + $this->metadata->archivedObjects() as $object) {
            if (NavigationItemKind::Object === $kind && $object->id === $id) {
                return $object->name;
            }
            if (NavigationItemKind::View !== $kind) {
                continue;
            }
            foreach ($object->views as $view) {
                if ($view->id === $id) {
                    return ViewKind::Grid === $view->kind ? $object->name.'/'.$view->name : throw NavigationRefused::formView($object->name.'/'.$view->name);
                }
            }
        }

        throw NavigationRefused::noTarget($kind->value, $id);
    }

    /**
     * @param string|null $id the section renamed; null for a new one
     */
    private function nameError(string $name, ?string $id): ?Message
    {
        return match (true) {
            1 !== preg_match(self::NAME_PATTERN, $name) || \strlen($name) > self::MAX_NAME_LENGTH => new Message('metadata.navigation.name_invalid', 'Lowercase letters and digits, words joined by underscores, %max% characters at most.', ['max' => self::MAX_NAME_LENGTH]),
            [] !== array_filter($this->navigation->sections(), static fn (array $section): bool => $section['name'] === $name && $section['id'] !== $id) => new Message('metadata.navigation.name_taken', 'Another section has this name.'),
            default => null,
        };
    }

    /**
     * @return array<string, list<Message>>
     */
    private static function labelErrors(string $label): array
    {
        $label = trim($label);
        if ('' === $label || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            return ['label' => [new Message('metadata.navigation.label_invalid', 'A label of 1 to %max% characters.', ['max' => self::MAX_LABEL_LENGTH])]];
        }

        return [];
    }
}
