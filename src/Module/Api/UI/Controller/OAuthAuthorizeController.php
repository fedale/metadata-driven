<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Api\Application\OAuth\AuthorizationServer;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Application\OAuth\OAuthChallenge;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The authorization page (OAuth 2, docs/api.md): a signed-in member allows an application to act
 * for them, or not. The main firewall's, so signing in (and its second factor) comes first, back
 * here after. The page shows the application, where it sends the member back, whether an admin
 * registered it, and what it asks; the request is validated again when the answer is posted.
 *
 * Its errors before the application and its redirect URI are known are shown here, never sent to
 * an address the request names (RFC 6749, 4.1.2.1).
 */
final class OAuthAuthorizeController extends AbstractController
{
    private const string CSRF = 'oauth-authorize';

    public function __construct(
        private readonly OAuthApps $apps,
        private readonly AuthorizationServer $server,
    ) {
    }

    #[Route('/oauth/authorize', name: 'oauth_authorize', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->apps->enabled()) {
            throw new NotFoundHttpException('Applications are turned off in this workspace.');
        }
        $member = ($this->getUser() ?? throw $this->createAccessDeniedException())->getUserIdentifier();
        // Before anything is fetched for the request (an application's metadata document).
        if (!$this->apps->memberAllowed($member)) {
            return $this->refused('oauth.authorize.error.not_allowed', Response::HTTP_FORBIDDEN);
        }
        $issuer = $request->getSchemeAndHttpHost();
        $clientId = $request->query->getString('client_id');
        $client = '' === $clientId ? null : $this->apps->forConsent($clientId);
        if (null === $client) {
            return $this->refused('oauth.authorize.error.unknown_client', Response::HTTP_BAD_REQUEST);
        }

        try {
            $authorization = $this->server->validateAuthorization($request);
        } catch (OAuthServerException $e) {
            // An invalid redirect URI is invalid_client: shown here, never followed.
            return null === $e->getRedirectUri() || 'invalid_client' === $e->getErrorType()
                ? $this->refused('oauth.authorize.error.invalid_request', Response::HTTP_BAD_REQUEST, $e->getHint() ?? $e->getMessage())
                : $this->server->error($e, $issuer);
        }
        if (!$this->targetsThisWorkspace($request)) {
            return $this->server->error(self::invalidTarget($authorization), $issuer);
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
                return $this->refused('oauth.authorize.error.expired', Response::HTTP_BAD_REQUEST);
            }

            return $this->server->completeAuthorization($authorization, $member, 'allow' === $request->request->getString('decision'), $issuer);
        }

        return $this->render('oauth/authorize.html.twig', [
            'client' => $client,
            'scopes' => array_map(static fn ($scope): string => $scope->getIdentifier(), $authorization->getScopes()),
            'redirect_host' => parse_url((string) ($authorization->getRedirectUri() ?? $client->redirectUris[0] ?? ''), \PHP_URL_HOST),
            'csrf' => self::CSRF,
        ], self::unframed(new Response()));
    }

    /** The page is never shown in another site's frame: no click on Allow made for the member. */
    private static function unframed(Response $response): Response
    {
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }

    /**
     * RFC 8707's resource, when the application names one: a resource of this workspace, the
     * audience its tokens are good for.
     */
    private function targetsThisWorkspace(Request $request): bool
    {
        $resource = $request->query->get('resource');
        if (null === $resource) {
            return true;
        }
        $resource = rtrim((string) $resource, '/');
        $allowed = [$request->getSchemeAndHttpHost()];
        foreach (OAuthChallenge::RESOURCES as $path) {
            $allowed[] = OAuthChallenge::resource($request, $path);
        }

        return \in_array($resource, $allowed, true);
    }

    private static function invalidTarget(AuthorizationRequestInterface $authorization): OAuthServerException
    {
        $registered = $authorization->getClient()->getRedirectUri();
        $redirectUri = $authorization->getRedirectUri() ?? (\is_array($registered) ? ($registered[0] ?? null) : $registered);
        $state = $authorization->getState();
        if (\is_string($redirectUri) && null !== $state) {
            $redirectUri .= (str_contains($redirectUri, '?') ? '&' : '?').http_build_query(['state' => $state]);
        }

        return new OAuthServerException('The resource is not one of this workspace.', 0, 'invalid_target', 400, null, \is_string($redirectUri) ? $redirectUri : null);
    }

    private function refused(string $message, int $status, ?string $detail = null): Response
    {
        return $this->render('oauth/refused.html.twig', ['message' => $message, 'detail' => $detail], self::unframed(new Response(status: $status)));
    }
}
