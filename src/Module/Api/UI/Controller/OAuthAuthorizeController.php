<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Api\Application\OAuth\AuthorizationServer;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Application\OAuth\OAuthChallenge;
use App\Module\Api\Domain\OAuth\OAuthClient;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use App\Module\Portal\Contract\PortalPrincipalInterface;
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
 * here after. A portal's application is sent on to its portal's own page
 * (/portal/<object>/oauth/authorize, the portal firewall's), where its people allow it. The page shows the application, where it sends the member back, whether an admin
 * registered it, and what it asks; the request is validated again when the answer is posted.
 *
 * Its errors before the application and its redirect URI are known are shown here, never sent to
 * an address the request names (RFC 6749, 4.1.2.1).
 */
final class OAuthAuthorizeController extends AbstractController
{
    private const string CSRF = 'oauth-authorize';

    /** As long as the column keeping it with the code. */
    private const int NONCE_MAX_LENGTH = 255;

    public function __construct(
        private readonly OAuthApps $apps,
        private readonly AuthorizationServer $server,
        private readonly PortalIdentitiesInterface $portalIdentities,
    ) {
    }

    #[Route('/oauth/authorize', name: 'oauth_authorize', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->apps->enabled()) {
            throw new NotFoundHttpException('Applications are turned off in this workspace.');
        }
        // A portal's application signs its people in through their portal, with the request as
        // it came (the application knows one authorization endpoint, the workspace's).
        $portalObject = $this->apps->portalObjectOf($request->query->getString('client_id'));
        if (null !== $portalObject && $request->isMethod('GET')) {
            return $this->redirect($this->generateUrl('oauth_portal_authorize', ['object' => $portalObject]).'?'.$request->getQueryString());
        }
        // The page is open to anyone (security.yaml), for the redirect above: a member signs in
        // first (and gives their second factor), back here after.
        if (!$this->isGranted('ROLE_USER')) {
            throw $this->createAccessDeniedException('Sign in to allow an application.');
        }
        $member = ($this->getUser() ?? throw $this->createAccessDeniedException())->getUserIdentifier();
        // Before anything is fetched for the request (an application's metadata document).
        if (!$this->apps->memberAllowed($member)) {
            return $this->refused('oauth.authorize.error.not_allowed', Response::HTTP_FORBIDDEN);
        }
        $clientId = $request->query->getString('client_id');
        $client = '' === $clientId ? null : $this->apps->forConsent($clientId);
        if (null === $client || $client->isPortal()) {
            return $this->refused('oauth.authorize.error.unknown_client', Response::HTTP_BAD_REQUEST);
        }

        return $this->authorize($request, $member, $client, 'oauth/authorize.html.twig', 'oauth/refused.html.twig', []);
    }

    /**
     * A portal's application, allowed by a person signed in to that portal (the portal firewall's,
     * so its sign-in comes first, back here after). A first-party one, the workspace's own
     * frontend, is allowed at once: its people only sign in.
     */
    #[Route('/portal/{object}/oauth/authorize', name: 'oauth_portal_authorize', requirements: ['object' => PortalIdentitiesInterface::OBJECT_REQUIREMENT], methods: ['GET', 'POST'])]
    public function portal(string $object, Request $request): Response
    {
        if (!$this->apps->enabled()) {
            throw new NotFoundHttpException('Applications are turned off in this workspace.');
        }
        $user = $this->getUser();
        if (!$user instanceof PortalPrincipalInterface || $object !== $user->portalObject()) {
            throw $this->createAccessDeniedException('Sign in to this portal to allow its application.');
        }
        $identifier = $user->getUserIdentifier();
        // Registered for this very portal, looked up without fetching anything.
        $clientId = $request->query->getString('client_id');
        $client = $object === $this->apps->portalObjectOf($clientId) ? $this->apps->forConsent($clientId) : null;
        if (null === $client) {
            return $this->refused('oauth.authorize.error.unknown_client', Response::HTTP_BAD_REQUEST, template: 'oauth/portal_refused.html.twig', extra: ['object' => $object]);
        }
        if (!$this->apps->memberAllowed($identifier, $client)) {
            return $this->refused('oauth.authorize.error.not_allowed', Response::HTTP_FORBIDDEN, template: 'oauth/portal_refused.html.twig', extra: ['object' => $object]);
        }

        return $this->authorize($request, $identifier, $client, 'oauth/portal_authorize.html.twig', 'oauth/portal_refused.html.twig', [
            'object' => $object,
            'email' => $this->portalIdentities->active($identifier)->email ?? $identifier,
        ]);
    }

    /**
     * The request validated, then allowed (posted, or at once for a first-party application) or
     * shown for consent.
     *
     * @param non-empty-string     $identifier
     * @param array<string, mixed> $extra      the templates' other variables
     */
    private function authorize(Request $request, string $identifier, OAuthClient $client, string $template, string $refusedTemplate, array $extra): Response
    {
        $issuer = $request->getSchemeAndHttpHost();
        try {
            $authorization = $this->server->validateAuthorization($request);
        } catch (OAuthServerException $e) {
            // An invalid redirect URI is invalid_client: shown here, never followed.
            return null === $e->getRedirectUri() || 'invalid_client' === $e->getErrorType()
                ? $this->refused('oauth.authorize.error.invalid_request', Response::HTTP_BAD_REQUEST, $e->getHint() ?? $e->getMessage(), $refusedTemplate, $extra)
                : $this->server->error($e, $issuer);
        }
        if (!$this->targetsThisWorkspace($request)) {
            return $this->server->error(self::invalidTarget($authorization), $issuer);
        }
        // OpenID Connect's nonce, kept with the code and put in its ID token, against replays.
        $nonce = $request->query->all()['nonce'] ?? null;
        if (null !== $nonce && (!\is_string($nonce) || \strlen($nonce) > self::NONCE_MAX_LENGTH)) {
            return $this->refused('oauth.authorize.error.invalid_request', Response::HTTP_BAD_REQUEST, \sprintf('The nonce is a string of %d characters at most.', self::NONCE_MAX_LENGTH), $refusedTemplate, $extra);
        }
        $nonce = '' === $nonce ? null : $nonce;
        if ($client->firstParty) {
            return $this->server->completeAuthorization($authorization, $identifier, true, $issuer, $nonce);
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
                return $this->refused('oauth.authorize.error.expired', Response::HTTP_BAD_REQUEST, template: $refusedTemplate, extra: $extra);
            }

            return $this->server->completeAuthorization($authorization, $identifier, 'allow' === $request->request->getString('decision'), $issuer, $nonce);
        }

        return $this->render($template, [
            'client' => $client,
            'scopes' => array_map(static fn ($scope): string => $scope->getIdentifier(), $authorization->getScopes()),
            'redirect_host' => parse_url((string) ($authorization->getRedirectUri() ?? $client->redirectUris[0] ?? ''), \PHP_URL_HOST),
            'csrf' => self::CSRF,
            ...$extra,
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

    /**
     * @param array<string, mixed> $extra
     */
    private function refused(string $message, int $status, ?string $detail = null, string $template = 'oauth/refused.html.twig', array $extra = []): Response
    {
        return $this->render($template, ['message' => $message, 'detail' => $detail, ...$extra], self::unframed(new Response(status: $status)));
    }
}
