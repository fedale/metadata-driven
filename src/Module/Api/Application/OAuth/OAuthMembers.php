<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Domain\OAuth\OAuthClient;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\CurrentWorkspace;

/**
 * Who may allow an application to act for them: an active member of the workspace holding
 * api.tokens, as for a personal token; or, for a portal's application, an active identity of
 * that very portal (a portal user holds no api.tokens: their portal roles give records only).
 * Checked when they allow it, at every refresh and on every request.
 *
 * A member never allows a portal's application, nor a portal user a members' one, nor one
 * portal's people another portal's. A portal's application kept to some portal roles, its people
 * holding none of them neither: losing the last one stops it at the next request.
 */
final readonly class OAuthMembers
{
    public function __construct(
        private UserManagerInterface $users,
        private AccessCheckerInterface $access,
        private CurrentWorkspace $workspace,
        private PortalIdentitiesInterface $portal,
        private WorkspaceRolesInterface $roles,
    ) {
    }

    /**
     * @param OAuthClient|null $client null: before the application is known (the consent page
     *                                 checks a member first, then the application)
     */
    public function allowed(string $identifier, ?OAuthClient $client = null): bool
    {
        if (RoleAudience::Portal === RoleAudience::of($identifier)) {
            $identity = $this->portal->active($identifier);

            return null !== $identity && (null === $client || ($identity->object === $client->portalObject && $client->admitsRoles($this->roles->rolesOf($identifier))));
        }

        return (null === $client || !$client->isPortal())
            && $this->users->isActiveMember($identifier, $this->workspace->id())
            && $this->access->userHolds($identifier, Permissions::API_TOKENS);
    }
}
