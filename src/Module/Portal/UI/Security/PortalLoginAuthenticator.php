<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Security;

use App\Module\Portal\Application\Security\PortalLogin;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\PasswordUpgradeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * The sign-in of a portal object's portal, /portal/<object>/login: the value typed (an email, a
 * username, a phone… the object's sign-in fields) and the password. A form_login can't do it: the
 * portal is in the address, and the value is looked up in that portal only
 * ("<object>/<value>", PortalLogin, read by PortalUserProvider).
 *
 * Also the firewall's entry point: a page of a portal asked for with no one signed in goes to
 * that portal's sign-in, or to /portal/login when the address names none.
 */
final class PortalLoginAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    public const string LOGIN_ROUTE = 'portal_login';

    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST') && self::LOGIN_ROUTE === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): Passport
    {
        $object = self::object($request) ?? '';
        $login = trim($request->request->getString('login'));
        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $login);

        return new Passport(
            new UserBadge(PortalLogin::identifier($object, $login)),
            new PasswordCredentials($request->request->getString('password')),
            [
                new CsrfTokenBadge('authenticate', $request->request->getString('_csrf_token')),
                new PasswordUpgradeBadge($request->request->getString('password')),
            ],
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        $object = self::object($request) ?? '';
        $target = $this->getTargetPath($request->getSession(), $firewallName);
        $this->removeTargetPath($request->getSession(), $firewallName);
        // Only a page of the same portal: a target saved by another portal's page would open on
        // no one signed in there.
        if (null !== $target && str_starts_with((string) parse_url($target, \PHP_URL_PATH), '/portal/'.$object.'/')) {
            return new RedirectResponse($target);
        }

        return new RedirectResponse($this->urls->generate('portal_home', ['object' => $object]));
    }

    protected function getLoginUrl(Request $request): string
    {
        $object = self::object($request);

        return null === $object
            ? $this->urls->generate('portal_index')
            : $this->urls->generate(self::LOGIN_ROUTE, ['object' => $object]);
    }

    private static function object(Request $request): ?string
    {
        $object = $request->attributes->get('object');

        return \is_string($object) && '' !== $object ? $object : null;
    }
}
