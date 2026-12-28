<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Domain;

use App\Shared\Workspace\Workspaces;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The web server's question before it issues a certificate on demand (Caddy's on_demand_tls
 * "ask"): GET /_domain-allowed?domain=crm.acme.com answers 200 for a domain an active workspace
 * answers on, 404 for any other, so that nobody gets the server to request certificates for names
 * of their choosing.
 *
 * Answered here, above the workspace's resolution (HostWorkspaceListener, priority 40) and the
 * firewall: on any host, with no workspace, session or user. It tells no more than the DNS does.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 41)]
final class DomainAllowedListener
{
    public const string PATH = '/_domain-allowed';

    public function __construct(private readonly Workspaces $workspaces)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || self::PATH !== rawurldecode($request->getPathInfo())) {
            return;
        }
        if (!\in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $event->setResponse(new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'GET, HEAD']));

            return;
        }
        $domain = $request->query->get('domain');
        $workspace = \is_string($domain) && '' !== $domain ? $this->workspaces->byDomain($domain) : null;
        $allowed = null !== $workspace && $workspace->active;

        $event->setResponse(new Response($allowed ? 'allowed' : 'not allowed', $allowed ? Response::HTTP_OK : Response::HTTP_NOT_FOUND, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]));
    }
}
