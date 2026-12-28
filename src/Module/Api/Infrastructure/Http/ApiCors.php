<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Http;

use App\Module\Api\Application\OAuth\OAuthApps;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * CORS for the REST API and the token and revocation endpoints (docs/api.md#cors): a portal's
 * frontend in the browser, on its own origin, calls them. The origins allowed are those of the
 * workspace's portal applications (OAuthApps::corsOrigins()), never "*", computed per request:
 * no list to keep by hand. No credentials: the API takes a Bearer token, never a cookie.
 *
 * The preflight is answered before the router (priority 32), whose routes take no OPTIONS, and
 * the firewall (8), which would refuse it for want of a token; after the workspace is known from
 * the host (40).
 */
final class ApiCors
{
    private const array METHODS = ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'];

    private const array REQUEST_HEADERS = ['Authorization', 'Content-Type'];

    /** What a script may read of an answer, beyond the safe headers. */
    private const array EXPOSED_HEADERS = ['WWW-Authenticate', 'Retry-After', 'RateLimit-Limit', 'RateLimit-Remaining', 'Location', 'Content-Disposition'];

    /** How long a browser keeps a preflight's answer, in seconds. */
    private const int MAX_AGE = 600;

    public function __construct(
        private readonly OAuthApps $apps,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 33)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('OPTIONS') || !$request->headers->has('Access-Control-Request-Method') || !self::covers($request)) {
            return;
        }
        // Answered here whatever the origin: one not allowed gets no CORS header, so the browser
        // sends nothing after.
        $response = new Response(status: Response::HTTP_NO_CONTENT);
        $response->headers->set('Vary', 'Origin');
        $origin = $this->allowed($request);
        if (null !== $origin) {
            $response->headers->add([
                'Access-Control-Allow-Origin' => $origin,
                'Access-Control-Allow-Methods' => implode(', ', self::METHODS),
                'Access-Control-Allow-Headers' => implode(', ', self::REQUEST_HEADERS),
                'Access-Control-Max-Age' => (string) self::MAX_AGE,
            ]);
        }
        $event->setResponse($response);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->headers->has('Origin') || $request->isMethod('OPTIONS') || !self::covers($request)) {
            return;
        }
        $response = $event->getResponse();
        $response->setVary('Origin', false);
        $origin = $this->allowed($request);
        if (null !== $origin) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->set('Access-Control-Expose-Headers', implode(', ', self::EXPOSED_HEADERS));
        }
    }

    private static function covers(Request $request): bool
    {
        $path = rawurldecode($request->getPathInfo());

        return str_starts_with($path, ApiProblems::PATH_PREFIX) || \in_array($path, ['/oauth/token', '/oauth/revoke'], true);
    }

    /** The request's origin, when the workspace allows it. */
    private function allowed(Request $request): ?string
    {
        $origin = strtolower((string) $request->headers->get('Origin'));

        return '' !== $origin && \in_array($origin, $this->apps->corsOrigins(), true) ? $origin : null;
    }
}
