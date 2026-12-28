<?php

declare(strict_types=1);

namespace App\Module\Access\Contract;

/**
 * Work done as a member who holds one role and nothing else, for an admin to see what that role
 * sees. For reading only: what is written would have no author. Whether whoever is signed in may
 * look is the caller's to check.
 */
interface ActingRoleInterface
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     *
     * @throws \InvalidArgumentException no such role among the members'
     */
    public function actAs(string $role, callable $work): mixed;
}
