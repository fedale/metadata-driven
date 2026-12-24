<?php

declare(strict_types=1);

namespace App\Module\Access\Contract;

/**
 * Who may change a role, wherever it is changed for the signed-in user: the role pages, the MCP
 * tools, a package's upgrade from a draft. Editing a role changes every role containing it, so
 * each must give nothing you don't hold, and whoever holds any of them must hold nothing you
 * couldn't give. The super admin role is never edited.
 */
interface RoleEditabilityInterface
{
    public function isEditable(string $role): bool;

    /**
     * Who holds the role, directly or through a role containing it: members or not, from the
     * assignments themselves (a member removed keeps theirs; an email may get one ahead of its
     * account).
     *
     * @return list<string> emails
     */
    public function holdersOf(string $role): array;
}
