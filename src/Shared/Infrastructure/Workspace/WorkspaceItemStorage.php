<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace;

use Fedale\RbacBundle\Contract\ItemStorageInterface;
use Fedale\RbacBundle\Dto\AuthItem;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * The roles and permissions of the current workspace; none with no workspace selected (the system
 * console, the workspace:* commands, the migrations), without reading a table: only the workspaces'
 * schemas have them. fedale/rbac-bundle then finds no item, and grants nothing.
 */
#[AsDecorator(ItemStorageInterface::class)]
final readonly class WorkspaceItemStorage implements ItemStorageInterface
{
    public function __construct(
        private ItemStorageInterface $inner,
        private ConnectionCurrentWorkspace $current,
    ) {
    }

    public function getItem(string $name): ?AuthItem
    {
        return $this->current->isSelected() ? $this->inner->getItem($name) : null;
    }

    public function getChildren(string $name): array
    {
        return $this->current->isSelected() ? $this->inner->getChildren($name) : [];
    }

    public function getParents(string $name): array
    {
        return $this->current->isSelected() ? $this->inner->getParents($name) : [];
    }

    public function allItems(): iterable
    {
        return $this->current->isSelected() ? $this->inner->allItems() : [];
    }
}
