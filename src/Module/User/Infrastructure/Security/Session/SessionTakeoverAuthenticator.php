<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\Session;

use App\Module\User\Application\Session\PendingTakeover;
use App\Module\User\Application\Session\SessionPolicy;
use App\Module\User\Infrastructure\Security\Passkey\PasskeyBadge;
use App\Module\User\Infrastructure\Security\Passkey\PasskeyToken;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * The confirmation of a sign-in that signs the account's other sessions out (POST
 * /login/takeover, from the login page's dialog): signs in as the account of the PendingTakeover
 * kept in this browser's session, whose password was right two minutes ago at most.
 *
 * The user is loaded again (UserProvider): a membership removed in between still fails. The CSRF
 * token and the throttling are the login form's. Interactive, like the form: the sign-in revokes the
 * account's other sessions (RegisterSessionOnLogin).
 */
final class SessionTakeoverAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    use TargetPathTrait;

    public const string ROUTE = 'app_login_takeover';

    public function __construct(
        private readonly SessionPolicy $policy,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && self::ROUTE === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): Passport
    {
        $pending = $this->policy->isSingleSession() ? PendingTakeover::take($request->getSession(), $this->policy->now()) : null;
        if (null === $pending) {
            throw new CustomUserMessageAuthenticationException('The confirmation expired: sign in again.');
        }

        $badges = [new CsrfTokenBadge('authenticate', $request->getPayload()->getString('_csrf_token'))];
        if ($pending->rememberMe) {
            $badges[] = (new RememberMeBadge())->enable();
        }
        if ($pending->passkey) {
            $badges[] = new PasskeyBadge(confirmed: true);
        }

        return new SelfValidatingPassport(new UserBadge($pending->email), $badges);
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        return $passport->hasBadge(PasskeyBadge::class)
            ? new PasskeyToken($passport->getUser(), $firewallName, $passport->getUser()->getRoles())
            : parent::createToken($passport, $firewallName);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        return new RedirectResponse($this->getTargetPath($request->getSession(), $firewallName) ?? $this->urls->generate('app_home'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);

        return new RedirectResponse($this->urls->generate('app_login'));
    }

    public function isInteractive(): bool
    {
        return true;
    }
}
