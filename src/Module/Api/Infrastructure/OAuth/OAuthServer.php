<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth;

use App\Module\Api\Application\ApiKeyRefused;
use App\Module\Api\Application\OAuth\AuthorizationServer;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Application\OAuth\OidcClaims;
use App\Module\Api\Domain\OAuth\OAuthScope;
use App\Module\Api\Domain\OAuth\OAuthStorage;
use App\Module\Api\Domain\OAuth\OidcScope;
use App\Module\Api\Infrastructure\OAuth\Entity\AccessTokenEntity;
use App\Module\Api\Infrastructure\OAuth\Entity\UserEntity;
use Defuse\Crypto\Encoding;
use Defuse\Crypto\Key;
use League\OAuth2\Server\AuthorizationServer as LeagueAuthorizationServer;
use League\OAuth2\Server\CryptTrait;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The authorization server (league/oauth2-server) of the request's workspace: the authorization
 * code grant with PKCE, and its refresh, rotating; OpenID Connect's ID token and user info on top. Its access tokens are opaque (no signing key);
 * its codes and refresh tokens are payloads encrypted with a key derived from the kernel secret,
 * and known in the workspace's tables only, so one is refused in any other workspace.
 *
 * Between Symfony's requests and responses and league's PSR-7 ones, through the bridge.
 */
#[AsAlias(AuthorizationServer::class)]
final class OAuthServer implements AuthorizationServer
{
    use CryptTrait;

    private ?LeagueAuthorizationServer $server = null;

    private readonly PsrHttpFactory $toPsr;

    private readonly HttpFoundationFactory $toSymfony;

    public function __construct(
        private readonly OAuthRepositories $repositories,
        private readonly OAuthStorage $storage,
        private readonly ClockInterface $clock,
        private readonly ResponseFactoryInterface $responses,
        private readonly OidcExchange $oidc,
        private readonly OidcClaims $claims,
        private readonly OAuthApps $apps,
        ServerRequestFactoryInterface $serverRequests,
        StreamFactoryInterface $streams,
        UploadedFileFactoryInterface $files,
        #[Autowire('%kernel.secret%')]
        string $secret,
        #[Autowire(param: 'app.oauth.access_token_minutes')]
        private readonly int $accessTokenMinutes,
        #[Autowire(param: 'app.oauth.refresh_token_days')]
        private readonly int $refreshTokenDays,
    ) {
        $this->toPsr = new PsrHttpFactory($serverRequests, $streams, $files, $responses);
        $this->toSymfony = new HttpFoundationFactory();
        $this->encryptionKey = self::deriveKey($secret);
    }

    public function accessTokenSeconds(): int
    {
        return $this->accessTokenMinutes * 60;
    }

    /**
     * The authorization request, checked: its application known, its redirect URI one of the
     * application's, its scopes ours, PKCE S256.
     *
     * @throws OAuthServerException
     */
    public function validateAuthorization(Request $request): AuthorizationRequestInterface
    {
        return $this->server()->validateAuthorizationRequest($this->toPsr->createRequest($request));
    }

    /**
     * The member's answer: back to the application with a code, or with access_denied; the
     * issuer added (RFC 9207), as the metadata announces. The nonce (OpenID Connect) is kept with
     * the code, for its ID token.
     *
     * @param non-empty-string $member the member's email
     */
    public function completeAuthorization(AuthorizationRequestInterface $authorization, string $member, bool $approved, string $issuer, ?string $nonce = null): Response
    {
        $authorization->setUser(new UserEntity($member));
        $authorization->setAuthorizationApproved($approved);
        $this->oidc->authorizing($nonce);
        try {
            $response = $this->server()->completeAuthorizationRequest($authorization, $this->responses->createResponse());
        } catch (OAuthServerException $e) {
            $response = $e->generateHttpResponse($this->responses->createResponse());
        } finally {
            $this->oidc->authorizing(null);
        }

        return self::withIssuer($this->toSymfony->createResponse($response), $issuer);
    }

    /**
     * The token endpoint: a code, or a refresh token, for an access token. OAuth's errors as
     * OAuth's JSON.
     */
    public function token(Request $request): Response
    {
        $this->oidc->exchanging($request->getSchemeAndHttpHost());
        try {
            $response = $this->server()->respondToAccessTokenRequest($this->toPsr->createRequest($request), $this->responses->createResponse());
        } catch (OAuthServerException $e) {
            $response = $e->generateHttpResponse($this->responses->createResponse());
        }

        return $this->noStore($response);
    }

    /**
     * OpenID Connect's user info: the claims of the access token's scopes, for a token granting
     * openid. A refused token is answered as a resource server does (RFC 6750, 3.1).
     */
    public function userInfo(Request $request): Response
    {
        $authorization = (string) $request->headers->get('Authorization', '');
        $token = 1 === preg_match('/^Bearer\s+(\S+)$/i', $authorization, $match) ? $match[1] : '';
        if (!str_starts_with($token, AccessTokenEntity::MARK)) {
            return self::bearerError('invalid_request', 'An access token is sent in the Authorization header.', Response::HTTP_UNAUTHORIZED);
        }
        try {
            $access = $this->apps->authenticate(AccessTokenEntity::hash($token));
        } catch (ApiKeyRefused $e) {
            return self::bearerError('invalid_token', $e->getMessage(), Response::HTTP_UNAUTHORIZED);
        }
        if (!\in_array(OidcScope::OpenId->value, $access->scopes, true)) {
            return self::bearerError('insufficient_scope', 'The access token was not granted the openid scope.', Response::HTTP_FORBIDDEN);
        }
        $claims = $this->claims->claims($access->member, $access->scopes);
        if (null === $claims) {
            return self::bearerError('invalid_token', 'Its user may no longer sign in.', Response::HTTP_UNAUTHORIZED);
        }
        $response = new JsonResponse($claims);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Access-Control-Allow-Origin', '*');

        return $response;
    }

    /**
     * Token revocation (RFC 7009): an access token, or a refresh token and the access token it
     * came with, of the application that asks. Its answer is 200 whatever the token, so that none
     * is probed; an application not authenticated is refused.
     */
    public function revoke(Request $request): Response
    {
        $clientId = $request->request->getString('client_id', (string) $request->getUser());
        $secret = $request->request->getString('client_secret', (string) $request->getPassword());
        $client = '' === $clientId ? null : $this->storage->findClientByClientId($clientId);
        if (null === $client || !$this->repositories->validateClient($clientId, '' === $secret ? null : $secret, null)) {
            return $this->error(OAuthServerException::invalidClient($this->toPsr->createRequest($request)));
        }
        $token = $request->request->getString('token');
        $now = $this->clock->now();
        if (str_starts_with($token, AccessTokenEntity::MARK)) {
            $hash = AccessTokenEntity::hash($token);
            if ($this->storage->findAccess($hash)?->client->id === $client->id) {
                $this->storage->revokeAccessToken($hash, $now);
            }
        } elseif ('' !== $token) {
            try {
                $payload = json_decode($this->decrypt($token), true);
            } catch (\Throwable) {
                $payload = null;
            }
            if (\is_array($payload) && ($payload['client_id'] ?? null) === $client->clientId && \is_string($payload['refresh_token_id'] ?? null)) {
                $this->storage->revokeRefreshToken($payload['refresh_token_id'], $now);
                if (\is_string($payload['access_token_id'] ?? null)) {
                    $this->storage->revokeAccessToken(AccessTokenEntity::hash($payload['access_token_id']), $now);
                }
            }
        }

        return $this->noStore($this->responses->createResponse(200));
    }

    /**
     * An OAuth error: back to the application when its redirect URI is known (the issuer added),
     * as JSON otherwise.
     */
    public function error(OAuthServerException $e, ?string $issuer = null): Response
    {
        $response = $this->noStore($e->generateHttpResponse($this->responses->createResponse()));

        return null === $issuer ? $response : self::withIssuer($response, $issuer);
    }

    private static function bearerError(string $error, string $description, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'error_description' => $description], $status, [
            'WWW-Authenticate' => \sprintf('Bearer error="%s", error_description="%s"', $error, addcslashes($description, '"\\')),
            'Cache-Control' => 'no-store',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    private function noStore(ResponseInterface $response): Response
    {
        $symfony = $this->toSymfony->createResponse($response);
        $symfony->headers->set('Cache-Control', 'no-store');
        $symfony->headers->set('Pragma', 'no-cache');

        return $symfony;
    }

    private static function withIssuer(Response $response, string $issuer): Response
    {
        $location = $response->headers->get('Location');
        if (null !== $location && '' !== $location) {
            $fragment = '';
            if (false !== $hash = strpos($location, '#')) {
                $fragment = substr($location, $hash);
                $location = substr($location, 0, $hash);
            }
            $response->headers->set('Location', $location.(str_contains($location, '?') ? '&' : '?').http_build_query(['iss' => $issuer]).$fragment);
        }

        return $response;
    }

    private function server(): LeagueAuthorizationServer
    {
        if (null !== $this->server) {
            return $this->server;
        }
        $server = new LeagueAuthorizationServer(
            $this->repositories,
            $this->repositories,
            $this->repositories,
            new Entity\UnusedSigningKey(),
            $this->encryptionKey(),
            new IdTokenResponse($this->oidc, $this->claims),
        );
        $server->setDefaultScope(OAuthScope::RecordsRead->value);
        $server->revokeRefreshTokens(true);
        $accessTtl = new \DateInterval(\sprintf('PT%dM', $this->accessTokenMinutes));
        $refreshTtl = new \DateInterval(\sprintf('P%dD', $this->refreshTokenDays));

        $code = new PkceAuthCodeGrant($this->repositories, $this->repositories, new \DateInterval('PT5M'));
        $code->setRefreshTokenTTL($refreshTtl);
        $server->enableGrantType($code, $accessTtl);

        $refresh = new RefreshTokenGrant($this->repositories);
        $refresh->setRefreshTokenTTL($refreshTtl);
        $server->enableGrantType($refresh, $accessTtl);

        return $this->server = $server;
    }

    /**
     * A key of the encryption library, derived from the kernel secret: a password would be
     * stretched on every code and refresh token (PBKDF2), for nothing.
     */
    private function encryptionKey(): Key
    {
        if (!$this->encryptionKey instanceof Key) {
            throw new \LogicException('The encryption key is derived on construction.');
        }

        return $this->encryptionKey;
    }

    private static function deriveKey(string $secret): Key
    {
        $bytes = hash_hmac('sha256', 'oauth2-server encryption key', $secret, true);

        return Key::loadFromAsciiSafeString(Encoding::saveBytesToChecksummedAsciiSafeString(Key::KEY_CURRENT_VERSION, $bytes));
    }
}
