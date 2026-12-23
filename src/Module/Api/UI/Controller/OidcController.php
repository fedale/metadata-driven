<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Api\Application\OAuth\AuthorizationServer;
use App\Module\Api\Application\OAuth\IdTokenSigner;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Application\OAuth\OidcClaims;
use App\Module\Api\Domain\OAuth\OAuthClient;
use App\Module\Api\Domain\OAuth\OAuthScope;
use App\Module\Api\Domain\OAuth\OidcScope;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use App\Module\Portal\Contract\PortalPrincipalInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * OpenID Connect over the authorization server (docs/api.md#openid-connect): its discovery
 * document, its public keys, user info, and RP-initiated sign-out. A 404 while the workspace's
 * applications are off, or the installation has no signing key.
 *
 * Discovery, keys and user info are outside any firewall (security.yaml's oauth). Signing out is
 * the main firewall's, a member's; a portal's application is sent on to its portal's own
 * (/portal/<object>/oauth/logout, the portal firewall's), as for authorizing.
 */
final class OidcController extends AbstractController
{
    public function __construct(
        private readonly OAuthApps $apps,
        private readonly AuthorizationServer $server,
        private readonly IdTokenSigner $signer,
        private readonly OidcClaims $claims,
    ) {
    }

    #[Route('/.well-known/openid-configuration', name: 'oidc_configuration', methods: ['GET'])]
    public function configuration(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        return self::metadata([
            'issuer' => $request->getSchemeAndHttpHost(),
            'authorization_endpoint' => $this->generateUrl('oauth_authorize', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'token_endpoint' => $this->generateUrl('oauth_token', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'userinfo_endpoint' => $this->generateUrl('oidc_userinfo', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'jwks_uri' => $this->generateUrl('oidc_jwks', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'end_session_endpoint' => $this->generateUrl('oidc_logout', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'registration_endpoint' => $this->generateUrl('oauth_register', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'revocation_endpoint' => $this->generateUrl('oauth_revoke', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'scopes_supported' => [...OidcScope::values(), ...OAuthScope::values()],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'claims_supported' => ['sub', 'iss', 'aud', 'azp', 'exp', 'iat', 'auth_time', 'nonce', 'name', 'given_name', 'family_name', 'email', 'email_verified'],
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    #[Route('/oauth/jwks', name: 'oidc_jwks', methods: ['GET'])]
    public function jwks(): JsonResponse
    {
        $this->ensureEnabled();

        return self::metadata(['keys' => $this->signer->publicKeys()]);
    }

    #[Route('/oauth/userinfo', name: 'oidc_userinfo', methods: ['GET', 'POST'])]
    public function userInfo(Request $request): Response
    {
        $this->ensureEnabled();

        return $this->server->userInfo($request);
    }

    /**
     * RP-initiated sign-out (OpenID Connect RP-Initiated Logout 1.0): the application sends back
     * an ID token it was given (id_token_hint, expired or not), and where to go after
     * (post_logout_redirect_uri, one of its redirect URIs). The member is signed out only when
     * that ID token is theirs: an application never signs out someone else.
     */
    #[Route('/oauth/logout', name: 'oidc_logout', methods: ['GET', 'POST'])]
    public function logout(Request $request, Security $security): Response
    {
        $this->ensureEnabled();
        $hint = $this->hint($request);
        if (null === $hint) {
            return $this->refused('The id_token_hint is not an ID token of this workspace.');
        }
        [$claims, $client] = $hint;
        // A portal's application signs its people out of their portal, with the request as it
        // came: a 307 keeps a POST and its body.
        if (null !== $client->portalObject) {
            $query = $request->getQueryString();

            return $this->redirect($this->generateUrl('oidc_portal_logout', ['object' => $client->portalObject]).(null === $query ? '' : '?'.$query), Response::HTTP_TEMPORARY_REDIRECT);
        }

        return $this->signOut($request, $security, $claims, $client, $this->generateUrl('app_login'));
    }

    #[Route('/portal/{object}/oauth/logout', name: 'oidc_portal_logout', requirements: ['object' => PortalIdentitiesInterface::OBJECT_REQUIREMENT], methods: ['GET', 'POST'])]
    public function portalLogout(string $object, Request $request, Security $security): Response
    {
        $this->ensureEnabled();
        $hint = $this->hint($request);
        if (null === $hint || $object !== $hint[1]->portalObject) {
            return $this->refused('The id_token_hint is not an ID token of this portal.');
        }
        $user = $this->getUser();

        return $this->signOut($request, $security, $hint[0], $hint[1], $this->generateUrl('portal_login', ['object' => $object]), $user instanceof PortalPrincipalInterface && $object === $user->portalObject());
    }

    /**
     * The ID token hint, checked: signed by one of the published keys, issued here, for a live
     * application (client_id, when sent, the same). Its expiry isn't checked: it is a hint.
     *
     * @return array{array<string, mixed>, OAuthClient}|null
     */
    private function hint(Request $request): ?array
    {
        $hint = self::parameter($request, 'id_token_hint');
        $claims = null === $hint ? null : $this->signer->verify($hint);
        if (null === $claims || ($claims['iss'] ?? null) !== $request->getSchemeAndHttpHost() || !\is_string($claims['aud'] ?? null) || !\is_string($claims['sub'] ?? null)) {
            return null;
        }
        $clientId = self::parameter($request, 'client_id');
        if (null !== $clientId && $clientId !== $claims['aud']) {
            return null;
        }
        $client = $this->apps->known($claims['aud']);

        return null === $client ? null : [$claims, $client];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function signOut(Request $request, Security $security, array $claims, OAuthClient $client, string $fallback, bool $sameFirewall = true): Response
    {
        $redirectUri = self::parameter($request, 'post_logout_redirect_uri');
        if (null !== $redirectUri && !\in_array($redirectUri, $client->redirectUris, true)) {
            return $this->refused('The post_logout_redirect_uri is not one of the application\'s redirect URIs.');
        }
        $user = $this->getUser();
        if ($sameFirewall && null !== $user && $claims['sub'] === ($this->claims->claims($user->getUserIdentifier(), [])['sub'] ?? null)) {
            // Asked by the application, not posted by the page: no CSRF token to check. The
            // ID token proves the application signed this very person in.
            $security->logout(false);
        }
        if (null === $redirectUri) {
            return new RedirectResponse($fallback, Response::HTTP_SEE_OTHER);
        }
        $state = self::parameter($request, 'state');
        if (null !== $state && '' !== $state) {
            $redirectUri .= (str_contains($redirectUri, '?') ? '&' : '?').http_build_query(['state' => $state]);
        }

        return new RedirectResponse($redirectUri, Response::HTTP_SEE_OTHER);
    }

    /** A parameter of the query, or of the posted form (either is allowed); null for none, or not a string. */
    private static function parameter(Request $request, string $name): ?string
    {
        $value = ($request->isMethod('POST') ? $request->request->all() : $request->query->all())[$name] ?? null;

        return \is_string($value) ? $value : null;
    }

    private function refused(string $detail): Response
    {
        $response = $this->render('oauth/refused.html.twig', ['message' => 'oauth.authorize.error.invalid_request', 'detail' => $detail], new Response(status: Response::HTTP_BAD_REQUEST));
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }

    private function ensureEnabled(): void
    {
        if (!$this->apps->enabled() || !$this->signer->enabled()) {
            throw new NotFoundHttpException('OpenID Connect is off: the workspace\'s applications are turned off, or the installation has no signing key.');
        }
    }

    /**
     * Metadata, read by any client, a browser's too.
     *
     * @param array<string, mixed> $metadata
     */
    private static function metadata(array $metadata): JsonResponse
    {
        $response = new JsonResponse($metadata);
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->setPublic();
        $response->setMaxAge(300);

        return $response;
    }
}
