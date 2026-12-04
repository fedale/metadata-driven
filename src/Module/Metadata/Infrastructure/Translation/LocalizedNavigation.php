<?php

declare(strict_types=1);

namespace App\Module\Metadata\Infrastructure\Translation;

use App\Module\Metadata\Application\Navigation\WorkspaceNavigation;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationSectionDto;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\LocaleAwareInterface;

/**
 * The navigation with its sections' labels in the user's language (navigation.<name>), for
 * the home page: #[Target('localizedNavigation')] WorkspaceNavigationInterface. Its changes go
 * to the navigation as written, so a translated label is never saved back.
 *
 * The language follows the request (LocaleAwareInterface), as LocalizedMetadataRegistry's.
 */
#[AsAlias(WorkspaceNavigationInterface::class.' $localizedNavigation')]
final class LocalizedNavigation implements WorkspaceNavigationInterface, LocaleAwareInterface
{
    private string $locale;

    public function __construct(
        private readonly WorkspaceNavigation $navigation,
        private readonly TranslationCatalog $catalog,
        #[Autowire('%kernel.default_locale%')]
        string $defaultLocale,
    ) {
        $this->locale = $defaultLocale;
    }

    public function sections(): array
    {
        $texts = $this->catalog->textsOf($this->locale);

        return array_map(
            static fn (NavigationSectionDto $section): NavigationSectionDto => new NavigationSectionDto($section->id, $section->name, $texts[$section->translationKey()] ?? $section->label, $section->items),
            $this->navigation->sections(),
        );
    }

    public function hiddenObjects(): array
    {
        return $this->navigation->hiddenObjects();
    }

    public function createSection(string $name, string $label): string
    {
        return $this->navigation->createSection($name, $label);
    }

    public function relabelSection(string $id, string $label): void
    {
        $this->navigation->relabelSection($id, $label);
    }

    public function renameSection(string $id, string $name): void
    {
        $this->navigation->renameSection($id, $name);
    }

    public function moveSection(string $id, int $position): void
    {
        $this->navigation->moveSection($id, $position);
    }

    public function deleteSection(string $id): void
    {
        $this->navigation->deleteSection($id);
    }

    public function addItem(string $sectionId, NavigationItemKind $kind, string $targetId): string
    {
        return $this->navigation->addItem($sectionId, $kind, $targetId);
    }

    public function moveItem(string $itemId, string $sectionId, int $position): void
    {
        $this->navigation->moveItem($itemId, $sectionId, $position);
    }

    public function removeItem(string $itemId): void
    {
        $this->navigation->removeItem($itemId);
    }

    public function hideObject(string $objectId, bool $hidden): void
    {
        $this->navigation->hideObject($objectId, $hidden);
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }
}
