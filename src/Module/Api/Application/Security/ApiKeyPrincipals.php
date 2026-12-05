<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Security;

use App\Module\Access\Contract\PrincipalRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The roles of an API key, "api-key:<id>", for the access checks made by its identifier: a
 * workflow run by the key's write checks its steps against the key's role, as long as the key
 * may act (its role none once revoked, expired, or no longer given by its maker).
 */
#[AutoconfigureTag(PrincipalRolesInterface::TAG)]
final readonly class ApiKeyPrincipals implements PrincipalRolesInterface
{
    public function __construct(
        private ApiKeyManager $keys,
    ) {
    }

    public function rolesOf(string $identifier): ?array
    {
        if (!str_starts_with($identifier, ApiKeyUser::IDENTIFIER_PREFIX)) {
            return null;
        }
        $role = $this->keys->activeRole(substr($identifier, \strlen(ApiKeyUser::IDENTIFIER_PREFIX)));

        return null === $role ? [] : [$role];
    }
}
