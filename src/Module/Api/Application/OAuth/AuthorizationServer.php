<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The workspace's OAuth 2 authorization server, as its pages and endpoints use it: the
 * authorization code grant with PKCE S256, its refresh (rotating), token revocation, OpenID
 * Connect.
 */
interface AuthorizationServer
{
    /**
     * The authorization request, checked: its application known, its redirect URI one of the
     * application's, its scopes ours, PKCE S256.
     *
     * @throws OAuthServerException
     */
    public function validateAuthorization(Request $request): AuthorizationRequestInterface;

    /**
     * The member's answer: back to the application with a code, or with access_denied; the
     * issuer added (RFC 9207). The nonce of an OpenID Connect request goes into the ID token of
     * the code.
     *
     * @param non-empty-string $member the member's email
     */
    public function completeAuthorization(AuthorizationRequestInterface $authorization, string $member, bool $approved, string $issuer, ?string $nonce = null): Response;

    /** The token endpoint: a code, or a refresh token, for an access token. */
    public function token(Request $request): Response;

    /** OpenID Connect's user info, for a Bearer access token granting openid. */
    public function userInfo(Request $request): Response;

    /** Token revocation (RFC 7009). */
    public function revoke(Request $request): Response;

    /**
     * An OAuth error: back to the application when its redirect URI is known (the issuer added),
     * as JSON otherwise.
     */
    public function error(OAuthServerException $e, ?string $issuer = null): Response;
}
