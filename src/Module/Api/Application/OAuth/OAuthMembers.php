<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\CurrentWorkspace;

/**
 * Who may allow an application to act for them: an active member of the workspace holding
 * api.tokens, as for a personal token. Checked when they allow it, at every refresh and on
 * every request.
 */
final readonly class OAuthMembers
{
    public function __construct(
        private UserManagerInterface $users,
        private AccessCheckerInterface $access,
        private CurrentWorkspace $workspace,
    ) {
    }

    public function allowed(string $email): bool
    {
        return $this->users->isActiveMember($email, $this->workspace->id()) && $this->access->userHolds($email, Permissions::API_TOKENS);
    }
}
