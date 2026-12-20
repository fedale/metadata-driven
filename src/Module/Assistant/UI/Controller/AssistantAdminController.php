<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Assistant\Application\AssistantBudget;
use App\Module\Assistant\Application\AssistantSwitch;
use App\Module\Assistant\Application\ChatModel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The assistant on the workspace's settings (/admin/settings/assistant, admin.settings): turned on
 * or off, and the tokens of the month against the plan's. It can be turned on only once the
 * installation has a model (ASSISTANT_DSN).
 */
#[Route('/admin/settings/assistant', name: 'admin_settings_assistant')]
final class AssistantAdminController extends AbstractController
{
    public function __construct(
        private readonly AssistantSwitch $switch,
        private readonly AssistantBudget $budget,
        private readonly ChatModel $model,
        private readonly AccessCheckerInterface $access,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAllowed();

        return $this->render('admin/settings_assistant.html.twig', [
            'configured' => $this->model->configured(),
            'model' => $this->model->describe(),
            'enabled' => $this->switch->enabled(),
            'month' => $this->budget->thisMonth(),
            'toggle' => $this->toggleForm()->createView(),
        ]);
    }

    #[Route('/toggle', name: '_toggle', methods: ['POST'])]
    public function toggle(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $form = $this->toggleForm()->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $enabled = !$this->switch->enabled();
            if ($enabled && !$this->model->configured()) {
                $this->addFlash('error', $this->translator->trans('assistant.admin.no_model', ['%reason%' => $this->model->describe()]));
            } else {
                $this->switch->enable($enabled);
                $this->addFlash('success', $this->translator->trans($enabled ? 'assistant.admin.turned_on' : 'assistant.admin.turned_off'));
            }
        }

        return $this->redirectToRoute('admin_settings_assistant', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return FormInterface<mixed>
     */
    private function toggleForm(): FormInterface
    {
        return $this->forms->createNamedBuilder('toggle_assistant', FormType::class, null, [
            'action' => $this->generateUrl('admin_settings_assistant_toggle'),
        ])->getForm();
    }

    private function denyUnlessAllowed(): void
    {
        if (!$this->access->holds(Permissions::SETTINGS)) {
            throw $this->createAccessDeniedException('No permission to change the settings.');
        }
    }
}
