<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security;

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * An account whose password an admin gave (docs/internal/user-creation-plan.md) chooses its own
 * before anything else: every page sends it to the change of password, but that page, signing
 * out, and what the pages load (assets, the profiler). On a workspace's host and on the console
 * alike.
 *
 * Waiting for its second factor, a sign-in is skipped: the code comes first, then the change.
 * The API's requests carry a key, never this user.
 *
 * Priority 4, as TrackSessionActivity: after the firewall (8) has refreshed the session's user.
 */
#[AsEventListener(priority: 4)]
final class RequirePasswordChange
{
    public const string ROUTE = 'app_account_password_change';

    private const array ALLOWED_ROUTES = [self::ROUTE, 'app_logout'];

    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || \in_array($request->attributes->get('_route'), self::ALLOWED_ROUTES, true)
            || str_starts_with(rawurldecode($request->getPathInfo()), '/_') || str_starts_with(rawurldecode($request->getPathInfo()), '/assets/')) {
            return;
        }
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        if (!$user instanceof SecurityUser || $token instanceof TwoFactorTokenInterface || !$user->isPasswordChangeRequired()) {
            return;
        }

        $event->setResponse(new RedirectResponse($this->urls->generate(self::ROUTE), Response::HTTP_SEE_OTHER));
    }
}
