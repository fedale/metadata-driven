<?php

declare(strict_types=1);

namespace App\Module\User\UI\Controller;

use App\Module\User\Application\SingleSession\PendingTakeover;
use App\Module\User\Application\SingleSession\SessionTakeoverRequired;
use App\Module\User\Application\SingleSession\SingleSessionPolicy;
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
    public function login(Request $request, AuthenticationUtils $authentication, SingleSessionPolicy $singleSession): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        $error = $authentication->getLastAuthenticationError();
        $takeover = $error instanceof SessionTakeoverRequired && $request->hasSession()
            ? PendingTakeover::peek($request->getSession(), $singleSession->now())
            : null;

        return $this->render('security/login.html.twig', [
            'last_email' => $authentication->getLastUsername(),
            // A confirmation asked for is no error; one asked for too long ago signs in again.
            'error' => $error instanceof SessionTakeoverRequired ? null : $error,
            'takeover' => $takeover,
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
