<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Security;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\ApiKeyRefused;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Application\Security\ApiAppUser;
use App\Module\Api\Application\Security\ApiKeyUser;
use App\Module\Api\Application\Security\ApiPortalUser;
use App\Module\Api\Application\Security\ApiTokenUser;
use App\Module\Api\Application\Security\ApiUser;
use App\Module\Api\Domain\OAuth\OAuthScope;
use App\Module\Api\Infrastructure\OAuth\Entity\AccessTokenEntity;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * The api firewall's door (security.yaml): the bearer token of an /api/ request, a key of the
 * request's workspace (the host chose it before the firewall runs: HostWorkspaceListener),
 * acting as its role, a personal token, acting as its member, or an application's access token
 * (mdo_, OAuth 2), acting as the member who allowed it, or a portal's application's, acting as its
 * portal user (ApiPortalUser).
 */
final readonly class ApiKeyHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private ApiKeyManager $keys,
        private RequestStack $requests,
        private WorkspaceRolesInterface $roles,
        private OAuthApps $apps,
        private PortalIdentitiesInterface $portal,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        if (str_starts_with($accessToken, AccessTokenEntity::MARK)) {
            try {
                $access = $this->apps->authenticate(AccessTokenEntity::hash($accessToken));
            } catch (ApiKeyRefused $e) {
                throw new CustomUserMessageAuthenticationException($e->getMessage(), [], 0, $e);
            }
            // A token of OpenID Connect's scopes only signs its user in: it calls no API.
            if ([] === array_intersect($access->scopes, OAuthScope::values())) {
                throw new CustomUserMessageAuthenticationException('Invalid application token: it was granted no scope of the API, only OpenID Connect\'s.');
            }
            if ($access->client->isPortal()) {
                // A portal's application acts for its portal user, whose identity authenticate() found active.
                $identity = $this->portal->active($access->member) ?? throw new CustomUserMessageAuthenticationException('Invalid application token: its portal user may no longer sign in.');
                $app = new ApiPortalUser($access, $identity, $this->roles->rolesOf($access->member));
            } else {
                $app = new ApiAppUser($access, $this->roles->rolesOf($access->member));
            }

            return new UserBadge($app->getUserIdentifier(), static fn (): ApiUser => $app);
        }
        try {
            $key = $this->keys->authenticate($accessToken, $this->requests->getCurrentRequest()?->getClientIp());
        } catch (ApiKeyRefused $e) {
            throw new CustomUserMessageAuthenticationException($e->getMessage(), [], 0, $e);
        }
        $user = null === $key->owner ? new ApiKeyUser($key) : new ApiTokenUser($key, $this->roles->rolesOf($key->owner));

        return new UserBadge($user->getUserIdentifier(), static fn (): ApiUser => $user);
    }
}
