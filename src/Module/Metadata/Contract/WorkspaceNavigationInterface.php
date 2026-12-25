<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationSectionDto;
use App\Module\Metadata\Contract\Exception\MetadataException;

/**
 * The navigation of the current workspace: the sections of its home page, in their order, each
 * holding objects, forms, grid views and dashboards; and the objects hidden from it. An object in no section
 * and not hidden is listed under "Other".
 *
 * Autowired as #[Target('localizedNavigation')] WorkspaceNavigationInterface, the sections'
 * labels are in the user's language (the home page); otherwise as written (the admin).
 */
interface WorkspaceNavigationInterface
{
    /**
     * @return list<NavigationSectionDto> in their order
     */
    public function sections(): array;

    /**
     * @return list<string> the ids of the hidden objects
     */
    public function hiddenObjects(): array;

    /**
     * @return string the section's id
     *
     * @throws MetadataException a malformed or taken name, an empty or long label
     */
    public function createSection(string $name, string $label): string;

    /**
     * @throws MetadataException no such section, an empty or long label
     */
    public function relabelSection(string $id, string $label): void;

    /**
     * A new name, its label's translations following it.
     *
     * @throws MetadataException no such section, a malformed or taken name
     */
    public function renameSection(string $id, string $name): void;

    /**
     * @param int $position from 0; past the end, last
     *
     * @throws MetadataException no such section
     */
    public function moveSection(string $id, int $position): void;

    /**
     * Its items go with it; what they open stays, under "Other" when it is an object.
     *
     * @throws MetadataException no such section
     */
    public function deleteSection(string $id): void;

    /**
     * Adds an item at the end of the section.
     *
     * @return string the item's id
     *
     * @throws MetadataException no such section or target, a form view, a hidden object, or a
     *                           target already in the navigation
     */
    public function addItem(string $sectionId, NavigationItemKind $kind, string $targetId): string;

    /**
     * @param int $position from 0; past the end, last
     *
     * @throws MetadataException no such item or section
     */
    public function moveItem(string $itemId, string $sectionId, int $position): void;

    /**
     * @throws MetadataException no such item
     */
    public function removeItem(string $itemId): void;

    /**
     * @throws MetadataException no such object, or (hiding it) an object in a section
     */
    public function hideObject(string $objectId, bool $hidden): void;
}
