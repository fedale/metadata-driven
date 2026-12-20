<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Security;

use App\Shared\Api\ApiCaller;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Who an /api/ request is: a workspace key acting as its role (ApiKeyUser), a personal token
 * acting as its member (ApiTokenUser), or an application a member allowed, acting as them
 * (ApiAppUser). ROLE_API lets each through the door (security.yaml's access_control).
 */
interface ApiUser extends UserInterface, ApiCaller
{
    public const string ROLE = 'ROLE_API';

    /** What its requests are counted by (ApiRateLimit): the key, or the application and member. */
    public function rateLimitKey(): string;
}
