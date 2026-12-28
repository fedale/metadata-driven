<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Http;

use App\Module\Api\Application\OAuth\OAuthChallenge;
use App\Module\Api\Domain\OAuth\OAuthScope;
use App\Shared\Api\ApiCaller;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A personal token of the read scope, or an application not given records:write, reads only: any
 * /api/ request but a safe one (GET, HEAD, OPTIONS) is a 403, whatever its member may do; an
 * application's says the scope it lacks (insufficient_scope, RFC 6750). Checked by method, once the firewall (priority
 * 8) has let the token in: every endpoint that writes, today's and tomorrow's, is covered.
 */
final readonly class ApiTokenScope
{
    public function __construct(
        private Security $security,
        private OAuthChallenge $challenge,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 5)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        // The other paths' firewall is lazy: asking for its user would load it on every page.
        if (!$event->isMainRequest() || $request->isMethodSafe() || !str_starts_with(rawurldecode($request->getPathInfo()), ApiProblems::PATH_PREFIX)) {
            return;
        }
        $user = $this->security->getUser();
        if ($user instanceof ApiCaller && !$user->writes()) {
            $headers = $user->app() ? ['WWW-Authenticate' => $this->challenge->header($request, 'insufficient_scope', OAuthScope::RecordsWrite->value)] : [];

            throw new AccessDeniedHttpException('This token reads only.', headers: $headers);
        }
    }
}
