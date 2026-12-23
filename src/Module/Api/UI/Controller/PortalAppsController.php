<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use App\Module\Portal\Contract\PortalPrincipalInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The applications a portal user allowed (phase 2 of docs/internal/portal-plan.md), on their
 * portal: what each may do, until when, and taking the permission back, its tokens revoked. A
 * first-party application allowed itself at sign-in: taken back, it asks to sign in again.
 */
#[Route('/portal/{object}/applications', name: 'portal_apps', requirements: ['object' => PortalIdentitiesInterface::OBJECT_REQUIREMENT])]
final class PortalAppsController extends AbstractController
{
    private const string CSRF = 'portal_app_revoke';

    public function __construct(
        private readonly OAuthApps $apps,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function index(string $object): Response
    {
        $identifier = $this->portalUser($object);

        return $this->render('oauth/portal_apps.html.twig', [
            'object' => $object,
            'apps' => $this->apps->enabled() ? $this->apps->allowedBy($identifier) : [],
            'csrf' => self::CSRF,
        ]);
    }

    #[Route('/{id}/revoke', name: '_revoke', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
    public function revoke(string $object, string $id, Request $request): Response
    {
        $identifier = $this->portalUser($object);
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $client = $this->apps->find($id) ?? throw $this->createNotFoundException('No such application.');
        if ($this->apps->revokeFor($identifier, $id)) {
            $this->addFlash('success', $this->translator->trans('portal.apps.revoked', ['%name%' => $client->name]));
        }

        return $this->redirectToRoute('portal_apps', ['object' => $object], Response::HTTP_SEE_OTHER);
    }

    /** The portal user signed in to this portal (PortalRequestGuard keeps a session to its own). */
    private function portalUser(string $object): string
    {
        $user = $this->getUser();
        if (!$user instanceof PortalPrincipalInterface || $object !== $user->portalObject()) {
            throw $this->createAccessDeniedException('Sign in to this portal.');
        }

        return $user->getUserIdentifier();
    }
}
