<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth;

use App\Module\Api\Application\OAuth\IdTokenSigner;
use App\Module\Api\Application\OAuth\OAuthMembers;
use App\Module\Api\Domain\OAuth\OAuthScope;
use App\Module\Api\Domain\OAuth\OAuthStorage;
use App\Module\Api\Domain\OAuth\OidcScope;
use App\Module\Api\Infrastructure\OAuth\Entity\AccessTokenEntity;
use App\Module\Api\Infrastructure\OAuth\Entity\AuthCodeEntity;
use App\Module\Api\Infrastructure\OAuth\Entity\ClientEntity;
use App\Module\Api\Infrastructure\OAuth\Entity\RefreshTokenEntity;
use App\Module\Api\Infrastructure\OAuth\Entity\ScopeEntity;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Psr\Clock\ClockInterface;

/**
 * What league/oauth2-server reads and writes, on the current workspace's tables (OAuthStorage):
 * an application by its client_id, the codes and tokens it issues. One code, token or
 * application of another workspace is unknown here, so refused.
 */
final readonly class OAuthRepositories implements ClientRepositoryInterface, AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, RefreshTokenRepositoryInterface, ScopeRepositoryInterface
{
    public function __construct(
        private OAuthStorage $storage,
        private OAuthMembers $members,
        private ClockInterface $clock,
        private IdTokenSigner $signer,
        private OidcExchange $oidc,
    ) {
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $client = $this->storage->findClientByClientId($clientIdentifier);

        return null === $client || $client->isRevoked() ? null : new ClientEntity($client);
    }

    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        $client = $this->storage->findClientByClientId($clientIdentifier);
        if (null === $client || $client->isRevoked()) {
            return false;
        }
        if (!$client->confidential) {
            return true;
        }
        $hash = $this->storage->clientSecretHash($client->id);

        return null !== $hash && null !== $clientSecret && hash_equals($hash, hash('sha256', $clientSecret));
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new AccessTokenEntity();
        $token->setClient($clientEntity);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        if (null !== $userIdentifier && '' !== $userIdentifier) {
            $token->setUserIdentifier($userIdentifier);
        }

        return $token;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $client = self::client($accessTokenEntity->getClient());
        $this->storage->addAccessToken(
            AccessTokenEntity::hash($accessTokenEntity->getIdentifier()),
            $client,
            (string) $accessTokenEntity->getUserIdentifier(),
            array_values(array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $accessTokenEntity->getScopes())),
            $this->now(),
            $accessTokenEntity->getExpiryDateTime(),
        );
        $this->storage->touchClient($client, $this->now());
    }

    public function revokeAccessToken(string $tokenId): void
    {
        $this->storage->revokeAccessToken(AccessTokenEntity::hash($tokenId), $this->now());
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return $this->storage->isAccessTokenRevoked(AccessTokenEntity::hash($tokenId));
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->storage->addAuthCode(
            $authCodeEntity->getIdentifier(),
            self::client($authCodeEntity->getClient()),
            (string) $authCodeEntity->getUserIdentifier(),
            $authCodeEntity->getExpiryDateTime(),
            $this->oidc->authorizationNonce(),
        );
    }

    public function revokeAuthCode(string $codeId): void
    {
        $this->storage->revokeAuthCode($codeId, $this->now());
    }

    public function isAuthCodeRevoked(string $codeId): bool
    {
        return $this->storage->isAuthCodeRevoked($codeId);
    }

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $accessToken = $refreshTokenEntity->getAccessToken();
        $this->storage->addRefreshToken(
            $refreshTokenEntity->getIdentifier(),
            self::client($accessToken->getClient()),
            (string) $accessToken->getUserIdentifier(),
            AccessTokenEntity::hash($accessToken->getIdentifier()),
            $this->now(),
            $refreshTokenEntity->getExpiryDateTime(),
        );
    }

    public function revokeRefreshToken(string $tokenId): void
    {
        $this->storage->revokeRefreshToken($tokenId, $this->now());
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return $this->storage->isRefreshTokenRevoked($tokenId);
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        $scope = OAuthScope::tryFrom($identifier)
            // OpenID Connect's only while the installation has a signing key: no ID token to give.
            ?? ($this->signer->enabled() ? OidcScope::tryFrom($identifier) : null);

        return null === $scope ? null : new ScopeEntity($scope->value);
    }

    /**
     * Every scope of the API implies reading the records (the messages' and OpenID Connect's don't). A refresh is refused once the member may allow applications no
     * more (they left, were deactivated, lost api.tokens): it would issue a token they can't use.
     * So is one of a portal user whose access was deactivated or removed. A portal's application
     * never changes the model nor opens the members' messages: model:write and messages:* are dropped
     * (its people's roles give records only).
     *
     * A code's exchange ($authCodeId) is noted, with the nonce kept with the code: its access
     * token comes with an ID token (IdTokenResponse).
     */
    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        $client = self::entity($clientEntity)->client;
        if (null === $userIdentifier || !$this->members->allowed($userIdentifier, $client)) {
            throw OAuthServerException::invalidGrant('The member may no longer allow applications in this workspace.');
        }
        if (null !== $authCodeId) {
            $this->oidc->codeExchanged($this->storage->authCodeNonce($authCodeId));
        }
        if ($client->isPortal()) {
            $scopes = array_values(array_filter($scopes, static fn (ScopeEntityInterface $scope): bool => !\in_array($scope->getIdentifier(), [OAuthScope::ModelWrite->value, OAuthScope::MessagesRead->value, OAuthScope::MessagesWrite->value], true)));
        }
        $identifiers = array_values(array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $scopes));
        // Only a scope on the records implies reading them: one asking OpenID Connect's alone signs
        // its user in, one asking the messages' alone reads those, and each was consented to as that
        // (the consent page lists what it asked).
        if (OAuthScope::reads($identifiers) && !\in_array(OAuthScope::RecordsRead->value, $identifiers, true)) {
            $scopes[] = new ScopeEntity(OAuthScope::RecordsRead->value);
        }

        return array_values($scopes);
    }

    /** The application's id in the tables, as league/oauth2-server hands it back. */
    private static function client(ClientEntityInterface $client): string
    {
        return self::entity($client)->client->id;
    }

    private static function entity(ClientEntityInterface $client): ClientEntity
    {
        if (!$client instanceof ClientEntity) {
            throw new \LogicException('An application of this workspace only.');
        }

        return $client;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }
}
