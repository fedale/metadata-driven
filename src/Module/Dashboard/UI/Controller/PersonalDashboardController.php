<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Controller;

use App\Module\Dashboard\Application\DashboardCopy;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Domain\Model\Dashboard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The dashboards a member makes for themselves: the administrators' editor, offering only what the
 * member may read. They open at /d/<id>, as the others (DashboardController). One that is someone
 * else's is not found, as one that is not there.
 */
#[Route('/dashboards/mine', name: 'dashboard_mine_')]
final class PersonalDashboardController extends AbstractController
{
    public function __construct(
        private readonly PersonalDashboards $personal,
        private readonly Dashboards $dashboards,
        private readonly DashboardCopy $copy,
        #[Autowire(service: 'app.dashboard.personal.editor')]
        private readonly DashboardEditor $editor,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param string $from what to propose a first dashboard for: "object:<name>"; empty for an empty one
     * @param string $copy the dashboard to start from, by its name or id
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[MapQueryParameter] string $from = '', #[MapQueryParameter] string $copy = ''): Response
    {
        $this->denyUnlessAvailable();
        if (!$this->personal->hasRoom() && $request->isMethod('GET')) {
            $this->addFlash('error', $this->translator->trans('dashboard.mine.full', ['%max%' => PersonalDashboards::MAX]));

            return $this->redirectToRoute('dashboard_index');
        }
        // Read again when it is saved too: the page then says the same, if something is wrong.
        $copied = '' === $copy ? null : $this->copy->of($copy) ?? throw $this->createNotFoundException(\sprintf('There is no dashboard "%s" for you.', $copy));
        $form = $this->editor->form($copied['source'] ?? $this->editor->proposed($from))->handleRequest($request);
        $id = '';
        if ($form->isSubmitted() && $form->isValid() && $this->editor->saved($form, function () use (&$id, $form): void {
            $id = $this->personal->create(DashboardEditor::text($form, 'definition'));
        })) {
            $this->addFlash('success', $this->translator->trans('dashboard.mine.created'));

            return $this->redirectToRoute('dashboard_mine_edit', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('dashboard/mine/edit.html.twig', ['id' => null, 'heading' => null, 'form' => $form, 'from' => $from, 'notice' => null === $copied ? null : $this->translator->trans('dashboard.copy.notice', ['%count%' => $copied['left_out']]), 'starts' => $this->editor->starts()] + $this->editor->offered());
    }

    /** As the administrators' (DashboardAdminController::preview()). */
    #[Route('/new/preview', name: 'preview', methods: ['POST'])]
    public function preview(Request $request): Response
    {
        $this->denyUnlessAvailable();
        $preview = $this->editor->preview($request->request->getString('definition'));

        return $this->render('dashboard/admin/_preview.html.twig', $preview, new Response(status: [] === $preview['problems'] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/{id}', name: 'edit', requirements: ['id' => Dashboard::PERSONAL], methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request): Response
    {
        $dashboard = $this->mineOr404($id);
        $form = $this->editor->form($dashboard->source)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->editor->saved($form, fn () => $this->personal->update($dashboard, DashboardEditor::text($form, 'definition')))) {
            $this->addFlash('success', $this->translator->trans('admin.dashboard.saved'));

            return $this->redirectToRoute('dashboard_mine_edit', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('dashboard/mine/edit.html.twig', [
            'id' => $id,
            'heading' => $this->dashboards->definition($dashboard)->label,
            'form' => $form,
            'delete_form' => $this->deleteForm($id)->createView(),
        ] + $this->editor->offered());
    }

    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => Dashboard::PERSONAL], methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        $label = $this->dashboards->definition($this->mineOr404($id))->label;
        $form = $this->deleteForm($id)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->personal->delete($id);
            $this->addFlash('success', $this->translator->trans('dashboard.mine.deleted', ['%label%' => $label]));
        }

        return $this->redirectToRoute('dashboard_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return FormInterface<mixed>
     */
    private function deleteForm(string $id): FormInterface
    {
        return $this->editor->deleteForm($this->generateUrl('dashboard_mine_delete', ['id' => $id]));
    }

    private function mineOr404(string $id): Dashboard
    {
        return $this->personal->find($id) ?? throw $this->createNotFoundException(\sprintf('There is no dashboard "%s" of yours.', $id));
    }

    private function denyUnlessAvailable(): void
    {
        if (!$this->personal->available()) {
            throw $this->createAccessDeniedException('No permission to make dashboards of one\'s own.');
        }
    }
}
