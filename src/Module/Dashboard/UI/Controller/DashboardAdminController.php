<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Domain\Model\Dashboard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The dashboards of the no-code builder: each one is a YAML, written by hand or by the visual editor
 * (dashboard_editor_controller.js), checked against the objects and the roles when it is saved.
 */
#[Route('/admin/dashboards', name: 'admin_dashboard_')]
final class DashboardAdminController extends AbstractController
{
    public function __construct(
        private readonly DashboardAdministration $administration,
        private readonly Dashboards $dashboards,
        private readonly PersonalDashboards $personal,
        private readonly DashboardEditor $editor,
        private readonly SluggerInterface $slugger,
        private readonly AccessCheckerInterface $access,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAdministrator();
        $definitions = [];
        foreach ($this->administration->all() as $dashboard) {
            $definitions[$dashboard->name] = $this->dashboards->definition($dashboard);
        }

        return $this->render('dashboard/admin/index.html.twig', ['dashboards' => $definitions]);
    }

    /**
     * @param string $from     what to propose a first dashboard for: "object:<name>" or "form:<name>";
     *                         empty for an empty one
     * @param string $personal the id of one of one's own to make the workspace's: a new one from it, and
     *                         that one stays
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[MapQueryParameter] string $from = '', #[MapQueryParameter] string $personal = ''): Response
    {
        $this->denyUnlessAdministrator();
        if ('' !== $personal) {
            $mine = $this->personal->find($personal) ?? throw $this->createNotFoundException(\sprintf('There is no dashboard "%s" of yours.', $personal));
            $proposed = $mine->source;
            $name = $this->administration->freeName($this->nameLike($this->dashboards->definition($mine)->label));
        } else {
            $proposed = $this->editor->proposed($from);
            $name = null === $proposed ? null : $this->administration->freeName(explode(':', $from, 2)[1] ?? '');
        }
        $form = $this->editor->form($proposed, true, $name)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $name = DashboardEditor::text($form, 'name');
            if ($this->editor->saved($form, function () use ($name, $form): void {
                $this->administration->create($name, DashboardEditor::text($form, 'definition'));
            })) {
                $this->addFlash('success', $this->translator->trans('admin.dashboard.created', ['%name%' => $name]));

                return $this->redirectToRoute('admin_dashboard_edit', ['name' => $name], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('dashboard/admin/edit.html.twig', ['dashboard' => null, 'heading' => null, 'form' => $form, 'from' => $from, 'notice' => '' === $personal ? null : $this->translator->trans('admin.dashboard.from_personal'), 'starts' => $this->editor->starts()] + $this->editor->offered());
    }

    /**
     * The first tile of a dashboard not saved yet, as its reader would see it: what the visual editor
     * shows as one writes. Only reads, with the rights of whoever writes; what can't be saved is
     * refused with the reasons (422).
     */
    #[Route('/new/preview', name: 'preview', methods: ['POST'])]
    public function preview(Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $preview = $this->editor->preview($request->request->getString('definition'));

        return $this->render('dashboard/admin/_preview.html.twig', $preview, new Response(status: [] === $preview['problems'] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/{name}', name: 'edit', requirements: ['name' => Dashboard::NAME], methods: ['GET', 'POST'])]
    public function edit(string $name, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $dashboard = $this->dashboardOr404($name);
        $form = $this->editor->form($dashboard->source)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->editor->saved($form, fn () => $this->administration->update($dashboard, DashboardEditor::text($form, 'definition')))) {
            $this->addFlash('success', $this->translator->trans('admin.dashboard.saved'));

            return $this->redirectToRoute('admin_dashboard_edit', ['name' => $name], Response::HTTP_SEE_OTHER);
        }

        return $this->render('dashboard/admin/edit.html.twig', [
            'dashboard' => $dashboard,
            'heading' => $this->dashboards->definition($dashboard)->label,
            'form' => $form,
            'delete_form' => $this->deleteForm($name)->createView(),
        ] + $this->editor->offered());
    }

    #[Route('/{name}/delete', name: 'delete', requirements: ['name' => Dashboard::NAME], methods: ['POST'])]
    public function delete(string $name, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $this->dashboardOr404($name);
        $form = $this->deleteForm($name)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->administration->delete($name);
            $this->addFlash('success', $this->translator->trans('admin.dashboard.deleted', ['%name%' => $name]));
        }

        return $this->redirectToRoute('admin_dashboard_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return FormInterface<mixed>
     */
    private function deleteForm(string $name): FormInterface
    {
        return $this->editor->deleteForm($this->generateUrl('admin_dashboard_delete', ['name' => $name]));
    }

    /** A machine name from a label: "Le mie trattative" gives "le_mie_trattative". */
    private function nameLike(string $label): string
    {
        $name = ltrim((string) preg_replace('/[^a-z0-9]+/', '_', $this->slugger->slug($label)->lower()->toString()), '_0123456789');

        return '' === $name ? 'dashboard' : $name;
    }

    private function dashboardOr404(string $name): Dashboard
    {
        return $this->administration->find($name) ?? throw $this->createNotFoundException(\sprintf('There is no dashboard "%s".', $name));
    }

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the dashboards.');
        }
    }
}
