<?php

declare(strict_types=1);

namespace App\Module\User\UI\Controller;

use App\Module\User\Application\Passkey\PasskeyCeremony;
use App\Module\User\Application\Session\PendingTakeover;
use App\Module\User\Application\Session\SessionPolicy;
use App\Module\User\Application\Session\SessionTakeoverRequired;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * The login form; the firewall's form_login handles its submission and /logout.
 *
 * With one session per account (SECURITY_SINGLE_SESSION), a sign-in that would sign the account's other
 * sessions out comes back here waiting for its confirmation: the page asks for it in a dialog,
 * whose button posts to /login/takeover (SessionTakeoverAuthenticator).
 */
final class SecurityController extends AbstractController
{
    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(Request $request, AuthenticationUtils $authentication, SessionPolicy $sessionPolicy, PasskeyCeremony $passkeys): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        $error = $authentication->getLastAuthenticationError();
        $takeover = null;
        if ($request->hasPreviousSession()) {
            // Only the page that just asked may confirm: shown again (Cancel, a reload), it forgets.
            if ($error instanceof SessionTakeoverRequired) {
                $takeover = PendingTakeover::peek($request->getSession(), $sessionPolicy->now());
            } else {
                PendingTakeover::forget($request->getSession());
            }
        }

        return $this->render('security/login.html.twig', [
            'last_email' => $authentication->getLastUsername(),
            // A confirmation asked for is no error; one asked for too long ago signs in again.
            'error' => $error instanceof SessionTakeoverRequired ? null : $error,
            'takeover' => $takeover,
            'passkeys' => $passkeys->isAvailableOn($request->getHost()),
        ]);
    }

    #[Route('/login/takeover', name: 'app_login_takeover', methods: ['POST'])]
    public function takeover(): never
    {
        throw new \LogicException('Intercepted by the firewall (SessionTakeoverAuthenticator).');
    }

    #[Route('/logout', name: 'app_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the firewall logout.');
    }
}
