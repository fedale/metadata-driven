<?php

declare(strict_types=1);

namespace App\Module\Metadata\Domain\Repository;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;

/**
 * The rows of the current workspace's navigation. Positions are kept 0, 1, 2… by the writer.
 */
interface NavigationRepository
{
    /**
     * @return list<array{id: string, name: string, label: string}> in their order
     */
    public function sections(): array;

    /**
     * @return list<array{id: string, section: string, kind: NavigationItemKind, target: string}> by section, in their order
     */
    public function items(): array;

    /**
     * @return list<string> object ids
     */
    public function hidden(): array;

    public function insertSection(string $id, string $name, string $label, int $position): void;

    public function relabelSection(string $id, string $label): void;

    public function renameSection(string $id, string $name): void;

    public function deleteSection(string $id): void;

    /**
     * @param list<string> $ids every section, in its new order
     */
    public function orderSections(array $ids): void;

    public function insertItem(string $id, string $section, NavigationItemKind $kind, string $target, int $position): void;

    public function deleteItem(string $id): void;

    /**
     * Puts the items in the section, in this order: those moved from another section with them.
     *
     * @param list<string> $ids
     */
    public function orderItems(string $section, array $ids): void;

    public function hide(string $objectId, bool $hidden): void;
}
