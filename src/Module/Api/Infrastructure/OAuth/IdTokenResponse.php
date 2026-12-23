<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth;

use App\Module\Api\Application\OAuth\OidcClaims;
use App\Module\Api\Domain\OAuth\OidcScope;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

/**
 * The token endpoint's answer, with an ID token (OpenID Connect) when a code granting the openid
 * scope is exchanged; a refresh brings none (OpenID Connect Core, 12.2, leaves it optional).
 */
final class IdTokenResponse extends BearerTokenResponse
{
    public function __construct(
        private readonly OidcExchange $exchange,
        private readonly OidcClaims $claims,
    ) {
    }

    protected function getExtraParams(AccessTokenEntityInterface $accessToken): array
    {
        $scopes = array_values(array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $accessToken->getScopes()));
        $member = (string) $accessToken->getUserIdentifier();
        if (!$this->exchange->isCodeExchange() || !\in_array(OidcScope::OpenId->value, $scopes, true) || '' === $member) {
            return [];
        }
        $idToken = $this->claims->idToken($member, $accessToken->getClient()->getIdentifier(), $scopes, $this->exchange->issuer(), $this->exchange->codeNonce());

        return null === $idToken ? [] : ['id_token' => $idToken];
    }
}
