<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Security;

use App\Module\Portal\Application\Security\PortalUser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * What a signed-in portal user may open, past the firewall:
 *
 * - **its own portal only**: one firewall serves every portal object's portal (one session per
 *   browser), so a page of another object's portal sees no one signed in there, and goes to that
 *   portal's sign-in (signing in there signs out of the first);
 * - **nothing but the change of a password an admin gave**, until it is changed (as
 *   RequirePasswordChange does for members): every portal page sends there, but signing out and
 *   the links mailed (a reset clears the flag too).
 *
 * Priority 4, as RequirePasswordChange: after the firewall (8) has refreshed the session's user.
 */
#[AsEventListener(priority: 4)]
final class PortalRequestGuard
{
    public const string CHANGE_ROUTE = 'portal_password_change';

    /**
     * The pages of a portal that are anyone's: whoever is signed in to another portal too. An
     * application's sign-out (OpenID Connect) signs out only the person its ID token names.
     */
    private const array PUBLIC_ROUTES = ['portal_index', 'portal_index_login', PortalLoginAuthenticator::LOGIN_ROUTE, 'portal_logout', 'portal_password_forgot', 'portal_link', 'portal_signup', 'portal_signup_confirm', 'oidc_portal_logout'];

    /** The pages a portal user who must change their password may still open. */
    private const array WHILE_CHANGING = [self::CHANGE_ROUTE, 'portal_logout', 'portal_link', 'oidc_portal_logout'];

    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !str_starts_with(rawurldecode($request->getPathInfo()), '/portal')) {
            return;
        }
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof PortalUser) {
            return;
        }
        $route = $request->attributes->get('_route');
        $object = $request->attributes->get('object');
        if (\is_string($object) && $object !== $user->getObject() && !\in_array($route, self::PUBLIC_ROUTES, true)) {
            $event->setResponse(new RedirectResponse($this->urls->generate(PortalLoginAuthenticator::LOGIN_ROUTE, ['object' => $object]), Response::HTTP_SEE_OTHER));

            return;
        }
        if ($user->isPasswordChangeRequired() && !\in_array($route, self::WHILE_CHANGING, true)) {
            $event->setResponse(new RedirectResponse($this->urls->generate(self::CHANGE_ROUTE, ['object' => $user->getObject()]), Response::HTTP_SEE_OTHER));
        }
    }
}
