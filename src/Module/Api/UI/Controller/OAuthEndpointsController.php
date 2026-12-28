<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Api\Application\OAuth\AuthorizationServer;
use App\Module\Api\Application\OAuth\ClientRegistrationRefused;
use App\Module\Api\Application\OAuth\IdTokenSigner;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Application\OAuth\OAuthChallenge;
use App\Module\Api\Domain\OAuth\OAuthScope;
use App\Module\Api\Domain\OAuth\OidcScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The authorization server's endpoints an application calls itself (OAuth 2, docs/api.md): the
 * metadata of the workspace's protected resources (RFC 9728) and of its authorization server
 * (RFC 8414), the token endpoint, registration (RFC 7591) and revocation (RFC 7009). Outside any
 * firewall (security.yaml's oauth): the application authenticates in the request. Each is a 404
 * while the workspace's applications are off.
 */
final class OAuthEndpointsController extends AbstractController
{
    public function __construct(
        private readonly OAuthApps $apps,
        private readonly AuthorizationServer $server,
        #[Autowire(service: 'limiter.oauth_registration')]
        private readonly RateLimiterFactoryInterface $registrations,
        #[Autowire(service: 'limiter.oauth_token')]
        private readonly RateLimiterFactoryInterface $tokens,
        private readonly IdTokenSigner $signer,
    ) {
    }

    /** The resource's metadata: the path inserted after the well-known one, or none (the origin). */
    #[Route('/.well-known/oauth-protected-resource/{resource}', name: 'oauth_protected_resource', requirements: ['resource' => 'api|mcp'], methods: ['GET'])]
    #[Route('/.well-known/oauth-protected-resource', name: 'oauth_protected_resource_root', methods: ['GET'])]
    public function protectedResource(Request $request, ?string $resource = null): JsonResponse
    {
        $this->ensureEnabled();
        $origin = $request->getSchemeAndHttpHost();

        return self::metadata([
            'resource' => null === $resource ? $origin : OAuthChallenge::resource($request, $resource),
            'authorization_servers' => [$origin],
            // The MCP server has no tool for the messages.
            'scopes_supported' => 'api' === $resource ? OAuthScope::values() : OAuthScope::suggested(),
            'bearer_methods_supported' => ['header'],
        ]);
    }

    #[Route('/.well-known/oauth-authorization-server', name: 'oauth_authorization_server', methods: ['GET'])]
    public function authorizationServer(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        return self::metadata([
            'issuer' => $request->getSchemeAndHttpHost(),
            'authorization_endpoint' => $this->generateUrl('oauth_authorize', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'token_endpoint' => $this->generateUrl('oauth_token', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'registration_endpoint' => $this->generateUrl('oauth_register', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'revocation_endpoint' => $this->generateUrl('oauth_revoke', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'scopes_supported' => $this->scopes(),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    #[Route('/oauth/token', name: 'oauth_token', methods: ['POST'])]
    public function token(Request $request): Response
    {
        $this->ensureEnabled();
        $limit = $this->tokens->create((string) $request->getClientIp())->consume();
        if (!$limit->isAccepted()) {
            return new JsonResponse(['error' => 'slow_down', 'error_description' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
        }

        return $this->server->token($request);
    }

    #[Route('/oauth/register', name: 'oauth_register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        $limit = $this->registrations->create((string) $request->getClientIp())->consume();
        if (!$limit->isAccepted()) {
            return new JsonResponse(['error' => 'invalid_client_metadata', 'error_description' => 'Too many registrations from this address: try again later.'], Response::HTTP_TOO_MANY_REQUESTS);
        }
        try {
            $metadata = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $metadata = null;
        }
        if (!\is_array($metadata)) {
            return new JsonResponse(['error' => 'invalid_client_metadata', 'error_description' => 'The body is a JSON object.'], Response::HTTP_BAD_REQUEST);
        }
        try {
            $registered = $this->apps->registerDynamic($metadata);
        } catch (ClientRegistrationRefused $e) {
            return new JsonResponse(['error' => $e->error, 'error_description' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
        $client = $registered->client;
        $body = [
            'client_id' => $client->clientId,
            'client_id_issued_at' => $client->createdAt->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => null === $registered->secret ? 'none' : ($metadata['token_endpoint_auth_method'] ?? 'client_secret_basic'),
            'scope' => implode(' ', $this->scopes()),
        ];
        if (null !== $registered->secret) {
            $body['client_secret'] = $registered->secret;
            $body['client_secret_expires_at'] = 0;
        }

        return new JsonResponse($body, Response::HTTP_CREATED, ['Cache-Control' => 'no-store']);
    }

    #[Route('/oauth/revoke', name: 'oauth_revoke', methods: ['POST'])]
    public function revoke(Request $request): Response
    {
        $this->ensureEnabled();

        return $this->server->revoke($request);
    }

    /**
     * The scopes an application may ask: OpenID Connect's too while the installation has a
     * signing key.
     *
     * @return list<string>
     */
    private function scopes(): array
    {
        return $this->signer->enabled() ? [...OidcScope::values(), ...OAuthScope::values()] : OAuthScope::values();
    }

    private function ensureEnabled(): void
    {
        if (!$this->apps->enabled()) {
            throw new NotFoundHttpException('Applications are turned off in this workspace.');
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
