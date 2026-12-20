<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth;

use App\Module\Api\Domain\OAuth\RedirectUris;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RequestEvent;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The authorization code grant as OAuth 2.1 and the MCP authorization specification want it:
 * PKCE with S256 for every application, confidential ones too (league/oauth2-server allows none
 * for those, and "plain" for all); a loopback redirect URI (RFC 8252) matched on any port, on
 * localhost too.
 */
final class PkceAuthCodeGrant extends AuthCodeGrant
{
    public function validateAuthorizationRequest(ServerRequestInterface $request): AuthorizationRequestInterface
    {
        $query = $request->getQueryParams();
        if (!\is_string($query['code_challenge'] ?? null) || '' === $query['code_challenge']) {
            throw OAuthServerException::invalidRequest('code_challenge', 'A code challenge (PKCE, S256) is required.');
        }
        if ('S256' !== ($query['code_challenge_method'] ?? null)) {
            throw OAuthServerException::invalidRequest('code_challenge_method', 'The code challenge method must be S256.');
        }

        return parent::validateAuthorizationRequest($request);
    }

    protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
    {
        $allowed = $client->getRedirectUri();
        if (!RedirectUris::matches(\is_array($allowed) ? array_values($allowed) : [$allowed], $redirectUri)) {
            $this->getEmitter()->emit(new RequestEvent(RequestEvent::CLIENT_AUTHENTICATION_FAILED, $request));

            throw OAuthServerException::invalidClient($request);
        }
    }
}
