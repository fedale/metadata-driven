<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Security;

use App\Module\Api\Domain\ApiKey;
use App\Shared\Api\ApiCaller;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Who an /api/ request is: a workspace key acting as its role (ApiKeyUser), or a personal token
 * acting as its member (ApiTokenUser). ROLE_API lets either through the door (security.yaml's
 * access_control).
 */
interface ApiUser extends UserInterface, ApiCaller
{
    public const string ROLE = 'ROLE_API';

    /** The key, or the personal token, the request came with. */
    public function apiKey(): ApiKey;
}
