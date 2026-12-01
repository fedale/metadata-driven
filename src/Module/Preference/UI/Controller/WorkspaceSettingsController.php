<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Preference\Contract\PreferenceLevel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The workspace's settings, for whoever holds admin.settings: its theme and its language, the
 * defaults of its members and of its pages before signing in.
 */
final class WorkspaceSettingsController extends AbstractController
{
    public function __construct(
        private readonly AccessCheckerInterface $access,
        private readonly PreferenceForm $form,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/admin/settings', name: 'admin_settings', methods: ['GET', 'POST'])]
    public function show(Request $request): Response
    {
        if (!$this->access->holds(Permissions::SETTINGS)) {
            throw $this->createAccessDeniedException('No permission to change the settings of the workspace.');
        }
        $form = $this->form->handle(PreferenceLevel::Workspace, $request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->addFlash('success', $this->translator->trans('preference.saved'));

            return $this->redirectToRoute('admin_settings', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('preference/settings.html.twig', [
            'level' => PreferenceLevel::Workspace->value,
            'form' => $form->createView(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
