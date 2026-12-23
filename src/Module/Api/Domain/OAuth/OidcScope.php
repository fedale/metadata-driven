<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * The scopes of OpenID Connect: what an application learns of whoever signs in, not what it may
 * do (OAuthScope). Offered only while the installation has a signing key (IdTokenSigner).
 */
enum OidcScope: string
{
    /** An ID token at the code's exchange, and the user info endpoint. */
    case OpenId = 'openid';
    /** Their name. */
    case Profile = 'profile';
    /** Their email address, and whether it was verified. */
    case Email = 'email';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $scope): string => $scope->value, self::cases());
    }
}
