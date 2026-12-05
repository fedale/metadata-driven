<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Security;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\ApiKeyRefused;
use App\Module\Api\Application\Security\ApiKeyUser;
use App\Module\Api\Application\Security\ApiTokenUser;
use App\Module\Api\Application\Security\ApiUser;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * The api firewall's door (security.yaml): the bearer token of an /api/ request, a key of the
 * request's workspace (the host chose it before the firewall runs: HostWorkspaceListener),
 * acting as its role, or a personal token, acting as its member.
 */
final readonly class ApiKeyHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private ApiKeyManager $keys,
        private RequestStack $requests,
        private WorkspaceRolesInterface $roles,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        try {
            $key = $this->keys->authenticate($accessToken, $this->requests->getCurrentRequest()?->getClientIp());
        } catch (ApiKeyRefused $e) {
            throw new CustomUserMessageAuthenticationException($e->getMessage(), [], 0, $e);
        }
        $user = null === $key->owner ? new ApiKeyUser($key) : new ApiTokenUser($key, $this->roles->rolesOf($key->owner));

        return new UserBadge($user->getUserIdentifier(), static fn (): ApiUser => $user);
    }
}
