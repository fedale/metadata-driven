<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Controller;

use App\Module\Portal\Application\Security\PortalUser;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * The portal's sign-in (the portal firewall's form_login), its sign-out and the page a portal
 * user lands on. The frontends that use the portal come with the next phases
 * (docs/internal/portal-plan.md): for now the landing page says who is signed in.
 */
final class PortalSecurityController extends AbstractController
{
    #[Route('/portal/login', name: 'portal_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authentication): Response
    {
        if ($this->getUser() instanceof PortalUser) {
            return $this->redirectToRoute('portal_home');
        }

        return $this->render('portal/login.html.twig', [
            'last_email' => $authentication->getLastUsername(),
            'error' => $authentication->getLastAuthenticationError(),
        ]);
    }

    #[Route('/portal', name: 'portal_home', methods: ['GET'])]
    public function home(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof PortalUser) {
            throw $this->createAccessDeniedException('The portal is for its own users.');
        }

        return $this->render('portal/home.html.twig', ['email' => $user->getEmail()]);
    }

    #[Route('/portal/logout', name: 'portal_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the portal firewall\'s logout.');
    }
}
