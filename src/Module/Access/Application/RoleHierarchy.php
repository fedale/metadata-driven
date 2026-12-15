<?php

declare(strict_types=1);

namespace App\Module\Access\Application;

use Fedale\RbacBundle\Contract\ItemStorageInterface;

/**
 * Roles down the hierarchy: the roles given, and those they contain, and so on. A permission
 * among the items given is no role and is left out; a cycle stops where a role was seen.
 */
final class RoleHierarchy
{
    public function __construct(private readonly ItemStorageInterface $items)
    {
    }

    /**
     * @param iterable<string> $items
     *
     * @return list<string> sorted
     */
    public function expand(iterable $items): array
    {
        $roles = [];
        foreach ($items as $item) {
            $this->collect($item, $roles);
        }
        sort($roles);

        return $roles;
    }

    /**
     * @param list<string> $roles
     */
    private function collect(string $name, array &$roles): void
    {
        if (\in_array($name, $roles, true) || true !== $this->items->getItem($name)?->isRole()) {
            return;
        }
        $roles[] = $name;
        foreach ($this->items->getChildren($name) as $child) {
            $this->collect($child, $roles);
        }
    }
}
