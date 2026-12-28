<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Http;

use App\Module\Api\Application\OAuth\OAuthChallenge;
use App\Module\Api\Application\Security\ApiPortalUser;
use App\Module\Api\Domain\OAuth\OAuthScope;
use App\Shared\Api\ApiCaller;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * What a token or an application was given, checked by path and method once the firewall (priority
 * 8) has let it in, whatever its member may do; an application's 403 says the scope it lacks
 * (insufficient_scope, RFC 6750). Every endpoint is covered, today's and tomorrow's:
 *
 * - the messages (/api/v1/conversations, /api/v1/messages) take the messages' own scopes, a
 *   personal token made with them, and never a key;
 * - anything else is the records', the MCP server included: a personal token of the read scope, or
 *   an application not given records:write, does the safe requests only (GET, HEAD, OPTIONS), and
 *   an application given the messages alone none.
 */
final readonly class ApiTokenScope
{
    private const string MESSAGES = '#^/api/v1/(conversations|messages)(/|$)#D';
    /** Who one is, and the API described for them: whatever was given. */
    private const array ANYONES = ['/api/v1/me', '/api/v1/openapi.json'];

    public function __construct(
        private Security $security,
        private OAuthChallenge $challenge,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 5)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $path = rawurldecode($request->getPathInfo());
        $mcp = ApiProblems::MCP_PATH === $path;
        // The other paths' firewall is lazy: asking for its user would load it on every page.
        if (!$event->isMainRequest() || (!$mcp && !str_starts_with($path, ApiProblems::PATH_PREFIX))) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof ApiCaller) {
            return;
        }
        // The MCP server takes POST alone: each of its tools checks whether it may write.
        $reads = $mcp || $request->isMethodSafe();
        if (1 === preg_match(self::MESSAGES, $path)) {
            if ($user instanceof ApiPortalUser) {
                // No scope to ask for: it is never given them.
                throw new AccessDeniedHttpException('The messages are the members\', not a portal\'s.');
            }
            if (!($reads ? $user->readsMessages() : $user->writesMessages())) {
                $this->refuse($request, $user, $reads ? OAuthScope::MessagesRead : OAuthScope::MessagesWrite, match (true) {
                    !$user->personal() => 'A key acts as a role, not as a person: it has no messages.',
                    $user->readsMessages() => 'This token reads only.',
                    default => 'This token was not given the messages.',
                });
            }

            return;
        }
        if ($reads && !$user->reads() && !\in_array($path, self::ANYONES, true)) {
            $this->refuse($request, $user, OAuthScope::RecordsRead, 'This token was not given the records.');
        }
        if (!$reads && !$user->writes()) {
            $this->refuse($request, $user, OAuthScope::RecordsWrite, 'This token reads only.');
        }
    }

    private function refuse(Request $request, ApiCaller $user, OAuthScope $needed, string $detail): never
    {
        throw new AccessDeniedHttpException($detail, headers: $user->app() ? ['WWW-Authenticate' => $this->challenge->header($request, 'insufficient_scope', $needed->value)] : []);
    }
}
