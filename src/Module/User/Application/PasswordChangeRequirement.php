<?php

declare(strict_types=1);

namespace App\Module\User\Application;

/**
 * Whether the signed-in account must change its password first, one an admin gave
 * (docs/internal/user-creation-plan.md), as the session carries it (reloaded on every request).
 * Implemented by the security user (Infrastructure), which the UI layer does not see.
 */
interface PasswordChangeRequirement
{
    public function isPasswordChangeRequired(): bool;
}
