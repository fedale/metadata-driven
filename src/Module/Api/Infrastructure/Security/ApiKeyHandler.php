<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Security;

use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\ApiKeyRefused;
use App\Module\Api\Application\Security\ApiKeyUser;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * The api firewall's door (security.yaml): the bearer token of an /api/ request, a key of the
 * request's workspace (the host chose it before the firewall runs: HostWorkspaceListener).
 */
final readonly class ApiKeyHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private ApiKeyManager $keys,
        private RequestStack $requests,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        try {
            $key = $this->keys->authenticate($accessToken, $this->requests->getCurrentRequest()?->getClientIp());
        } catch (ApiKeyRefused $e) {
            throw new CustomUserMessageAuthenticationException($e->getMessage(), [], 0, $e);
        }
        $user = new ApiKeyUser($key);

        return new UserBadge($user->getUserIdentifier(), static fn (): ApiKeyUser => $user);
    }
}
