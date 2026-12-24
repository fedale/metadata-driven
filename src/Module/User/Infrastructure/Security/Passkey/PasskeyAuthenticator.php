<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\Passkey;

use App\Module\User\Application\Passkey\PasskeyManager;
use App\Module\User\Application\Passkey\PasskeyRefused;
use App\Module\User\Application\Passkey\PendingCeremony;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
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
 * Signs in with a passkey (POST /login/passkey): the browser's answer to the options of
 * /login/passkey/options, kept in the session. It names the account; the user provider then says
 * whether it may sign in here (an active member, a system admin on the console), as with a
 * password. "Keep me signed in" and the throttling are the login form's.
 */
final class PasskeyAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    use TargetPathTrait;

    public const string ROUTE = 'app_login_passkey';

    public function __construct(
        private readonly PasskeyManager $passkeys,
        private readonly ClockInterface $clock,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && self::ROUTE === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): Passport
    {
        $options = PendingCeremony::takeSignIn($request->getSession(), $this->clock->now())
            ?? throw new CustomUserMessageAuthenticationException('Signing in with the passkey took too long: try again.');
        try {
            $email = $this->passkeys->authenticate($request->getPayload()->getString('credential'), $options, $request->getSchemeAndHttpHost());
        } catch (PasskeyRefused $e) {
            $this->logger->warning('A sign-in with a passkey was refused: {reason}', ['reason' => $e->getMessage(), 'exception' => $e]);

            throw new CustomUserMessageAuthenticationException('This passkey is not recognized: sign in with your password.', previous: $e);
        }

        return new SelfValidatingPassport(new UserBadge($email), [
            new CsrfTokenBadge('authenticate', $request->getPayload()->getString('_csrf_token')),
            new RememberMeBadge(),
            new PasskeyBadge(),
        ]);
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        return new PasskeyToken($passport->getUser(), $firewallName, $passport->getUser()->getRoles());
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
