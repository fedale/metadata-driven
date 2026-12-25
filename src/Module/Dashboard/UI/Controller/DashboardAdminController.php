<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Application\DashboardCatalogue;
use App\Module\Dashboard\Application\DashboardProposal;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\DashboardTiles;
use App\Module\Dashboard\Application\TileUnavailable;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Message\Message;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The dashboards of the no-code builder: each one is a YAML, written by hand or by the visual editor
 * (dashboard_editor_controller.js), checked against the objects and the roles when it is saved.
 */
#[Route('/admin/dashboards', name: 'admin_dashboard_')]
final class DashboardAdminController extends AbstractController
{
    /** A new one: a title to write, and the tiles to add. */
    private const string EMPTY = "label: ''\ntiles: []\n";

    private const string EXAMPLE = <<<'YAML'
        label: Sales
        # description: What it is about
        # roles: [ROLE_SALES]                   # optional: every member when omitted
        filters:                                # optional: shared by the tiles, chosen by the reader
          - name: period
            type: period                        # or record, choice
            label: Closed
            fields: { deal: closed_on }         # for each object, the field it is on
        tiles:
          - type: number                        # one number: count, or sum, avg, min or max of a field
            label: Open deals
            object: deal
            value: count
            filters:
              - { field: stage, operator: neq, value: won }
          - type: bar                           # also line (along a date) and pie
            label: Amount by month
            object: deal
            group_by: closed_on                 # or a related record's field: customer.city
            value: sum.amount
          - type: table                         # the records counted and measured by the values of a field
            label: Deals by month
            object: deal
            group_by: closed_on
            period: month                       # for a date: day, week, month, quarter or year
            values: [count, sum.amount]
          - type: records                       # some of the records, the newest first unless sorted
            label: Largest deals
            object: deal
            fields: [name, amount]
            sort: -amount
            limit: 5
            width: 12                           # of 12 columns
        YAML;

    public function __construct(
        private readonly DashboardAdministration $administration,
        private readonly Dashboards $dashboards,
        private readonly MetadataRegistryInterface $metadata,
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $localized,
        private readonly FormFactoryInterface $forms,
        private readonly DashboardCatalogue $catalogue,
        private readonly DashboardProposal $proposal,
        private readonly DashboardTiles $tiles,
        private readonly AccessCheckerInterface $access,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messages,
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
     * @param string $from what to propose a first dashboard for: "object:<name>" or "form:<name>";
     *                     empty for an empty one
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[MapQueryParameter] string $from = ''): Response
    {
        $this->denyUnlessAdministrator();
        $form = $this->definitionForm(null, ...$this->proposed($from))->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $name = self::text($form, 'name');
            if ($this->saved($form, function () use ($name, $form): void {
                $this->administration->create($name, self::text($form, 'definition'));
            })) {
                $this->addFlash('success', $this->translator->trans('admin.dashboard.created', ['%name%' => $name]));

                return $this->redirectToRoute('admin_dashboard_edit', ['name' => $name], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('dashboard/admin/edit.html.twig', ['dashboard' => null, 'heading' => null, 'form' => $form, 'objects' => $this->objects(), 'catalogue' => $this->catalogue->all(), 'example' => self::EXAMPLE, 'from' => $from, 'starts' => $this->starts()]);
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
        $content = $reason = $tile = null;
        $problems = [];
        try {
            $tile = $this->administration->verified($request->request->getString('definition'))->tiles[0];
            $content = $this->tiles->show($tile);
        } catch (InvalidDashboard $e) {
            // The only tile there is: its place says nothing.
            $problems = array_map(fn (Message $problem): string => (string) preg_replace('/\btiles\.1(\.|: )/', '', $this->messages->trans($problem)), $e->problems);
        } catch (TileUnavailable $e) {
            $reason = $e->reason;
        }

        return $this->render('dashboard/admin/_preview.html.twig', [
            'tile' => $tile,
            'content' => $content,
            'reason' => $reason,
            'problems' => $problems,
        ], new Response(status: [] === $problems ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/{name}', name: 'edit', requirements: ['name' => Dashboard::NAME], methods: ['GET', 'POST'])]
    public function edit(string $name, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $dashboard = $this->dashboardOr404($name);
        $form = $this->definitionForm($dashboard)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->saved($form, fn () => $this->administration->update($dashboard, self::text($form, 'definition')))) {
            $this->addFlash('success', $this->translator->trans('admin.dashboard.saved'));

            return $this->redirectToRoute('admin_dashboard_edit', ['name' => $name], Response::HTTP_SEE_OTHER);
        }

        return $this->render('dashboard/admin/edit.html.twig', [
            'dashboard' => $dashboard,
            'heading' => $this->dashboards->definition($dashboard)->label,
            'form' => $form,
            'objects' => $this->objects(),
            'catalogue' => $this->catalogue->all(),
            'example' => self::EXAMPLE,
            'delete_form' => $this->deleteForm($dashboard)->createView(),
        ]);
    }

    #[Route('/{name}/delete', name: 'delete', requirements: ['name' => Dashboard::NAME], methods: ['POST'])]
    public function delete(string $name, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $dashboard = $this->dashboardOr404($name);
        $form = $this->deleteForm($dashboard)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->administration->delete($name);
            $this->addFlash('success', $this->translator->trans('admin.dashboard.deleted', ['%name%' => $name]));
        }

        return $this->redirectToRoute('admin_dashboard_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return array{name?: string, source?: string} the proposal, with a name no dashboard has
     */
    private function proposed(string $from): array
    {
        [$kind, $name] = [...explode(':', $from, 2), ''];
        $source = match (true) {
            '' === $from => null,
            'object' === $kind && $this->metadata->hasObject($name) => $this->proposal->ofObject($name),
            'form' === $kind && $this->metadata->hasForm($name) => $this->proposal->ofForm($name),
            default => throw $this->createNotFoundException(\sprintf('There is nothing to propose a dashboard from: "%s".', $from)),
        };
        if (null === $source) {
            return [];
        }
        $base = substr($name, 0, Dashboard::MAX_NAME_LENGTH - 4);
        for ($free = $base, $i = 2; !$this->administration->isFree($free); ++$i) {
            $free = $base.'_'.$i;
        }

        return ['name' => $free, 'source' => $source];
    }

    /**
     * What a dashboard can be proposed from.
     *
     * @return array{objects: array<string, string>, forms: array<string, string>} "from" => label
     */
    private function starts(): array
    {
        $starts = ['objects' => [], 'forms' => []];
        foreach ($this->localized->allObjects() as $object) {
            $starts['objects']['object:'.$object->name] = $object->labelPlural;
        }
        foreach ($this->localized->allForms() as $form) {
            $starts['forms']['form:'.$form->name] = $form->label;
        }
        asort($starts['objects']);
        asort($starts['forms']);

        return $starts;
    }

    /**
     * Every object by name, with the types of its fields: what a tile may name.
     *
     * @return array<string, array<string, string>> object => field => type
     */
    private function objects(): array
    {
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            $objects[$object->name] = [];
            foreach ($object->fields as $name => $field) {
                $objects[$object->name][$name] = $field->type;
            }
        }
        ksort($objects);

        return $objects;
    }

    /**
     * @param FormInterface<mixed> $form
     * @param \Closure(): void     $save
     */
    private function saved(FormInterface $form, \Closure $save): bool
    {
        try {
            $save();

            return true;
        } catch (InvalidDashboard $e) {
            $input = $form->get($e->ofName ? 'name' : 'definition');
            foreach ($e->problems as $problem) {
                $input->addError(new FormError($this->messages->trans($problem)));
            }
        }

        return false;
    }

    /**
     * The name is the identity of a dashboard: set at creation only.
     *
     * @return FormInterface<mixed>
     */
    private function definitionForm(?Dashboard $dashboard, ?string $name = null, string $source = self::EMPTY): FormInterface
    {
        $builder = $this->forms->createNamedBuilder('dashboard', FormType::class, null === $dashboard ? ['name' => $name, 'definition' => $source] : ['definition' => $dashboard->source]);
        if (null === $dashboard) {
            $builder->add('name', TextType::class, ['label' => 'admin.machine_name', 'help' => 'admin.dashboard.name_help']);
        }

        return $builder
            ->add('definition', TextareaType::class, [
                'label' => 'admin.form.definition',
                'attr' => ['rows' => 24, 'class' => 'md-code-input', 'spellcheck' => 'false'],
            ])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function deleteForm(Dashboard $dashboard): FormInterface
    {
        return $this->forms->createNamedBuilder('delete_dashboard', FormType::class, null, [
            'action' => $this->generateUrl('admin_dashboard_delete', ['name' => $dashboard->name]),
        ])->getForm();
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? $value : '';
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
