<?php

declare(strict_types=1);

namespace App\Module\Workflow\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Workflow\Application\Definition\Definition;
use App\Module\Workflow\Application\Definition\DefinitionParser;
use App\Module\Workflow\Application\EditorModel;
use App\Module\Workflow\Application\Engine\RunLog;
use App\Module\Workflow\Application\Engine\WorkflowQuota;
use App\Module\Workflow\Application\PathCatalog;
use App\Module\Workflow\Application\RunQueries;
use App\Module\Workflow\Application\TestRefused;
use App\Module\Workflow\Application\TriggerKind;
use App\Module\Workflow\Application\Webhook\WebhookTokens;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Application\WorkflowTester;
use App\Module\Workflow\Domain\Exception\InvalidWorkflowDefinition;
use App\Module\Workflow\Domain\Model\VersionStatus;
use App\Module\Workflow\Domain\Model\Workflow;
use App\Module\Workflow\Domain\Model\WorkflowVersion;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\SubmitButton;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The workflows' pages: the list in the order they run, the editor of a workflow's draft (visual
 * or YAML), its versions, its runs. A workspace's (WorkflowAdminController) and the system
 * admin's, in the console (ConsoleWorkflowController): the same pages, their routes under a prefix
 * of their own (routes(), "wf" in the templates).
 */
abstract class AbstractWorkflowController extends AbstractController
{
    protected const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    protected const string EXAMPLE = <<<'YAML'
        # When a person is created, after the write: a welcome pet for them.
        trigger: { on: created, object: person, when: after }   # on: created, updated, created_or_updated, deleted, manual; when: before or after
        steps:
          - key: named                                            # a step's key names its output: {{ named.passed }}
            type: filter                                          # goes on only if the condition holds
            when: { field: $trigger.record.full_name, op: not_empty }
          - key: pet
            type: create_record
            object: pet
            values: { name: 'Pet of {{ $trigger.record.full_name }}', owner: '{{ $trigger.record.id }}' }
            # act_as: ROLE_CLERK                                  # else, as whoever triggered the event
        YAML;

    public function __construct(
        protected readonly WorkflowManager $manager,
        protected readonly WorkflowRepository $workflows,
        private readonly RunQueries $runs,
        private readonly MetadataRegistryInterface $metadata,
        protected readonly AccessCheckerInterface $access,
        protected readonly FormFactoryInterface $forms,
        protected readonly TranslatorInterface $translator,
        private readonly PathCatalog $paths,
        private readonly WorkflowTester $tester,
        protected readonly WebhookTokens $webhooks,
        private readonly WorkflowQuota $quota,
        private readonly MessageTranslator $messages,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAllowed();
        $workflows = $this->workflows->all();

        return $this->render('admin/workflows.html.twig', [
            'rows' => array_map(fn (Workflow $workflow): array => [
                'workflow' => $workflow,
                'active' => $this->manager->activeVersion($workflow),
                'draft' => $this->manager->draft($workflow),
                'trigger' => $this->trigger($this->manager->activeVersion($workflow) ?? $this->manager->draft($workflow)),
                'move' => $this->moveForm($workflow)->createView(),
            ], $workflows),
            'summary' => $this->runs->summary(),
            // The workspace's steps this month, against its plan; the system's workflows have none.
            'usage' => $this->isConsole() ? null : $this->quota->thisMonth(),
        ]);
    }

    /**
     * Its trigger chosen from the cards, then the editor on a draft with no step yet; or, with
     * ?mode=yaml, its whole definition written there.
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $yaml = 'yaml' === $request->query->getString('mode');
        $form = ($yaml ? $this->editor(null, $this->example()) : $this->starter())->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $workflow = $this->manager->create($this->text($form, 'name'), $this->text($form, 'description'), $this->source($form));
                $this->recorded('created', $workflow);
                $this->addFlash('success', $this->translator->trans('admin.workflow.created', ['%name%' => $workflow->getName()]));

                return $this->redirectToRoute($this->routes().'edit', ['id' => $workflow->getId()->toRfc4122()], Response::HTTP_SEE_OTHER);
            } catch (InvalidWorkflowDefinition $e) {
                $this->errors($form, $e);
            }
        }

        return $this->render('admin/workflow_edit.html.twig', $this->editorPage(null, $form, [], $yaml ? self::parsed($this->text($form, 'definition')) : null));
    }

    #[Route('/{id}', name: 'edit', requirements: ['id' => self::UUID], methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $workflow = $this->workflowOr404($id);
        $active = $this->manager->activeVersion($workflow);
        $source = $this->manager->draft($workflow)?->getSource() ?? $active?->getSource() ?? $this->example();
        $definition = self::parsed($source);
        $form = $this->editor($workflow, $source, $definition)->handleRequest($request);
        $problems = [];
        $test = null;

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->manager->describe($workflow, $this->text($form, 'name'), $this->text($form, 'description'));
                $draft = $this->manager->saveDraft($workflow, $this->text($form, 'definition'));
                $definition = self::parsed($draft->getSource());
                if (self::clicked($form, 'test')) {
                    // Shown on the page, not redirected: the result is nowhere else.
                    $test = $this->test($form, $workflow, $draft->getSource());
                } else {
                    if (self::clicked($form, 'activate')) {
                        $version = $this->manager->activate($workflow);
                        $this->recorded('activated', $workflow, ['version' => $version->getNumber()]);
                        $this->addFlash('success', $this->translator->trans('admin.workflow.activated', ['%number%' => $version->getNumber()]));
                    } else {
                        $this->recorded('draft_saved', $workflow);
                        $this->addFlash('success', $this->translator->trans('admin.workflow.draft_saved'));
                    }

                    return $this->redirectToRoute($this->routes().'edit', ['id' => $id], Response::HTTP_SEE_OTHER);
                }
            } catch (InvalidWorkflowDefinition $e) {
                $problems = $this->errors($form, $e);
                if (self::clicked($form, 'activate')) {
                    $this->recorded('activated', $workflow, ['problems' => \count($problems)], refused: true);
                }
            }
        }

        return $this->render('admin/workflow_edit.html.twig', [
            ...$this->editorPage($workflow, $form, $problems, $definition, $test),
            ...$this->head($workflow),
            // The visual editor by default; the YAML when asked, after the YAML form was sent, or
            // when the YAML cannot be read.
            'mode' => 'yaml' === $request->query->getString('mode') || $form->isSubmitted() ? 'yaml' : (null === EditorModel::fromSource($source) ? 'unreadable' : 'visual'),
            'deactivate_form' => $this->actionForm('deactivate', $workflow)->createView(),
            // A workflow on a webhook: its address, made here, shown once.
            'webhook' => !$this->isConsole() && true === $definition?->trigger->isWebhook()
                ? ['made' => $this->webhooks->describe($id), 'form' => $this->actionForm('webhook', $workflow)->createView()]
                : null,
            'delete_form' => $this->actionForm('delete', $workflow)->createView(),
        ]);
    }

    #[Route('/{id}/deactivate', name: 'deactivate', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function deactivate(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $workflow = $this->workflowOr404($id);
        $form = $this->actionForm('deactivate', $workflow)->handleRequest($request);
        // Valid: its token checked, as every form that changes something.
        if ($form->isSubmitted() && $form->isValid()) {
            $this->manager->deactivate($workflow);
            $this->recorded('deactivated', $workflow);
            $this->addFlash('success', $this->translator->trans('admin.workflow.deactivated'));
        }

        return $this->redirectToRoute($this->routes().'edit', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $workflow = $this->workflowOr404($id);
        $form = $this->actionForm('delete', $workflow)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->manager->delete($workflow);
            $this->recorded('deleted', $workflow);
            $this->addFlash('success', $this->translator->trans('admin.workflow.deleted', ['%name%' => $workflow->getName()]));
        }

        return $this->redirectToRoute($this->routes().'index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * One place up or down in the list: the order the workflows of one event run in.
     */
    #[Route('/{id}/move', name: 'move', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function move(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $workflow = $this->workflowOr404($id);
        $form = $this->moveForm($workflow)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $ordered = $this->workflows->all();
            $at = array_search($workflow, $ordered, true);
            $up = $form->get('up');
            $to = $up instanceof SubmitButton && $up->isClicked() ? $at - 1 : $at + 1;
            if (\is_int($at) && isset($ordered[$to])) {
                [$ordered[$at], $ordered[$to]] = [$ordered[$to], $ordered[$at]];
                $this->manager->reorder(array_values($ordered));
                $this->recorded('moved', $workflow, ['position' => $to + 1]);
            }
        }

        return $this->redirectToRoute($this->routes().'index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/versions', name: 'versions', requirements: ['id' => self::UUID], methods: ['GET'])]
    public function versions(string $id): Response
    {
        $this->denyUnlessAllowed();
        $workflow = $this->workflowOr404($id);

        return $this->render('admin/workflow_versions.html.twig', [
            ...$this->head($workflow),
            'versions' => array_map(fn (WorkflowVersion $version): array => [
                'version' => $version,
                'reuse' => \in_array($version->getStatus(), [VersionStatus::Archived, VersionStatus::Deactivated], true) ? $this->reuseForm($version)->createView() : null,
            ], $this->workflows->versionsOf($workflow)),
        ]);
    }

    #[Route('/versions/{id}/reuse', name: 'reuse', requirements: ['id' => self::UUID], methods: ['POST'])]
    public function reuse(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $version = $this->workflows->findVersion(Uuid::fromString($id)) ?? throw $this->createNotFoundException('No such version.');
        $form = $this->reuseForm($version)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->manager->useAsDraft($version);
            $this->recorded('version_reused', $version->getWorkflow(), ['version' => $version->getNumber()]);
            $this->addFlash('success', $this->translator->trans('admin.workflow.reused', ['%number%' => $version->getNumber()]));
        }

        return $this->redirectToRoute($this->routes().'edit', ['id' => $version->getWorkflow()->getId()->toRfc4122()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/runs', name: 'runs', requirements: ['id' => self::UUID], methods: ['GET'])]
    public function runs(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $workflow = $this->workflowOr404($id);
        $status = $request->query->getString('status');
        $status = \in_array($status, ['completed', 'failed', 'refused', 'waiting', 'cancelled'], true) ? $status : null;

        return $this->render('admin/workflow_runs.html.twig', [
            ...$this->head($workflow),
            'status' => $status,
            'runs' => $this->runs->runsOf($workflow->getId()->toRfc4122(), $status),
        ]);
    }

    #[Route('/runs/{id}', name: 'run', requirements: ['id' => self::UUID], methods: ['GET'])]
    public function run(string $id): Response
    {
        $this->denyUnlessAllowed();
        $run = $this->runs->run($id) ?? throw $this->createNotFoundException('No such run.');

        return $this->render('admin/workflow_run.html.twig', [
            'run' => $run,
            'workflow' => $this->workflows->find(Uuid::fromString($run['workflow_id'])),
        ]);
    }

    /**
     * The prefix of the pages' route names: "admin_workflow_", "console_workflow_".
     */
    abstract protected function routes(): string;

    /**
     * Whether these are the system admin's: their workflows on the platform's events, no object,
     * no test on a record.
     */
    abstract protected function isConsole(): bool;

    abstract protected function denyUnlessAllowed(): void;

    /**
     * A change made on a workflow, for a page that keeps a record of them: the console's go to the
     * system admins' log. Nothing on a workspace's pages, which have no log yet.
     *
     * @param array<string, mixed> $details
     */
    protected function recorded(string $action, Workflow $workflow, array $details = [], bool $refused = false): void
    {
    }

    /**
     * A new workflow's definition, to start from.
     */
    protected function example(): string
    {
        return self::EXAMPLE;
    }

    /**
     * Every page gets the prefix of its routes ("wf") and whether it is the console's.
     *
     * @param array<string, mixed> $parameters
     */
    protected function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        return parent::render($view, ['wf' => $this->routes(), 'wf_console' => $this->isConsole(), ...$parameters], $response);
    }

    /**
     * What the head of a workflow's pages shows (admin/_workflow_header.html.twig): its versions'
     * badges, and the counts on the Versions and Runs tabs.
     *
     * @return array{workflow: Workflow, active: ?WorkflowVersion, draft: ?WorkflowVersion, version_count: int, run_count: int}
     */
    private function head(Workflow $workflow): array
    {
        return [
            'workflow' => $workflow,
            'active' => $this->manager->activeVersion($workflow),
            'draft' => $this->manager->draft($workflow),
            'version_count' => \count($this->workflows->versionsOf($workflow)),
            'run_count' => $this->runs->countOf($workflow->getId()->toRfc4122()),
        ];
    }

    private function workflowOr404(string $id): Workflow
    {
        return $this->workflows->find(Uuid::fromString($id)) ?? throw $this->createNotFoundException('No such workflow.');
    }

    /**
     * The test of the saved draft on the chosen record (WorkflowTester): its result, or null with
     * an error on the record's input.
     *
     * @param FormInterface<mixed> $form
     *
     * @throws InvalidWorkflowDefinition
     */
    private function test(FormInterface $form, Workflow $workflow, string $source): ?RunLog
    {
        $record = $form->get('test_record')->getData();
        try {
            return $this->tester->test($workflow->getName(), $source, \is_string($record) ? $record : null);
        } catch (TestRefused $e) {
            $form->get('test_record')->addError(new FormError($this->translator->trans('admin.workflow.test_'.$e->reason, ['%object%' => $e->object])));

            return null;
        }
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function clicked(FormInterface $form, string $button): bool
    {
        $submit = $form->has($button) ? $form->get($button) : null;

        return $submit instanceof SubmitButton && $submit->isClicked();
    }

    private static function parsed(string $source): ?Definition
    {
        try {
            return (new DefinitionParser())->parse($source);
        } catch (InvalidWorkflowDefinition) {
            return null;
        }
    }

    /**
     * What the version's trigger says, read back from its source: "person, created, after".
     */
    private function trigger(?WorkflowVersion $version): ?string
    {
        if (null === $version) {
            return null;
        }
        try {
            $trigger = (null === $version->getDefinition() ? (new DefinitionParser())->parse($version->getSource()) : (new DefinitionParser())->fromArray($version->getDefinition()))->trigger;
        } catch (InvalidWorkflowDefinition) {
            return null;
        }

        return $trigger->isPlatform() ? $trigger->on->value : \sprintf('%s, %s, %s', $trigger->object, $trigger->on->value, $trigger->when->value);
    }

    /**
     * @param FormInterface<mixed>       $form
     * @param list<array{string,string}> $problems
     *
     * @return array<string, mixed>
     */
    private function editorPage(?Workflow $workflow, FormInterface $form, array $problems, ?Definition $definition, ?RunLog $test = null): array
    {
        return [
            'workflow' => $workflow,
            'form' => $form,
            'problems' => $problems,
            // The console's session has no workspace: no objects.
            'objects' => $this->isConsole() ? [] : $this->metadata->allObjects(),
            'paths' => $this->paths->paths($definition),
            'test' => $test,
        ];
    }

    /**
     * Puts each error on its input when there is one ("name"), and lists the definition's by
     * their path in it.
     *
     * @param FormInterface<mixed> $form
     *
     * @return list<array{string, string}> path, message
     */
    private function errors(FormInterface $form, InvalidWorkflowDefinition $e): array
    {
        $problems = [];
        foreach ($e->errors as $path => $messages) {
            foreach ($messages as $message) {
                if ('name' === $path && $form->has('name')) {
                    $form->get('name')->addError(new FormError($this->messages->trans($message)));
                } else {
                    $problems[] = [$path, $this->messages->trans($message)];
                }
            }
        }
        if ([] !== $problems) {
            $form->get('definition')->addError(new FormError($this->translator->trans('admin.workflow.invalid', ['%count%' => \count($problems)])));
        }

        return $problems;
    }

    /**
     * What a new workflow starts from: the definition written, or the card's.
     *
     * @param FormInterface<mixed> $form
     */
    private function source(FormInterface $form): string
    {
        $kind = $form->has('kind') ? $form->get('kind')->getData() : null;

        return $kind instanceof TriggerKind ? $kind->starter() : $this->text($form, 'definition');
    }

    /**
     * A new workflow's name and the card of its trigger.
     *
     * @return FormInterface<mixed>
     */
    private function starter(): FormInterface
    {
        $kinds = TriggerKind::offered($this->isConsole());

        return $this->forms->createNamedBuilder('workflow', FormType::class, ['kind' => $kinds[0]])
            ->add('name', TextType::class, ['label' => 'admin.workflow.name'])
            ->add('description', TextType::class, ['label' => 'admin.workflow.description', 'required' => false])
            ->add('kind', EnumType::class, [
                'class' => TriggerKind::class,
                'choices' => $kinds,
                'expanded' => true,
                'label' => 'admin.workflow.trigger_kinds',
                'choice_label' => static fn (TriggerKind $kind): string => 'admin.workflow.kind_'.$kind->value,
            ])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function editor(?Workflow $workflow, string $source, ?Definition $definition = null): FormInterface
    {
        $builder = $this->forms->createNamedBuilder('workflow', FormType::class, [
            'name' => $workflow?->getName(),
            'description' => $workflow?->getDescription(),
            'definition' => $source,
        ])
            ->add('name', TextType::class, ['label' => 'admin.workflow.name'])
            ->add('description', TextType::class, ['label' => 'admin.workflow.description', 'required' => false])
            ->add('definition', TextareaType::class, [
                'label' => 'admin.workflow.definition',
                'attr' => ['rows' => 24, 'class' => 'md-code-input', 'spellcheck' => 'false'],
            ]);
        if (null !== $workflow && !$this->isConsole()) {
            $records = $this->tester->records($definition);
            $builder
                ->add('test_record', ChoiceType::class, [
                    'label' => 'admin.workflow.test_record',
                    'required' => false,
                    'placeholder' => '—',
                    'choices' => array_combine(array_map(static fn ($record): string => $record->label.' · '.substr($record->id, 0, 8), $records), array_map(static fn ($record): string => $record->id, $records)),
                    'choice_translation_domain' => false,
                    'help' => 'admin.workflow.test_help',
                ])
                ->add('test', SubmitType::class, ['label' => 'admin.workflow.test']);
        }
        if (null !== $workflow) {
            $builder
                ->add('save', SubmitType::class, ['label' => 'admin.workflow.save_draft'])
                ->add('activate', SubmitType::class, ['label' => 'admin.workflow.save_activate', 'attr' => ['class' => 'gv-btn gv-btn-primary']]);
        }

        return $builder->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function actionForm(string $action, Workflow $workflow): FormInterface
    {
        return $this->forms->createNamedBuilder($action.'_workflow', FormType::class, null, [
            'action' => $this->generateUrl($this->routes().$action, ['id' => $workflow->getId()->toRfc4122()]),
        ])->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function moveForm(Workflow $workflow): FormInterface
    {
        return $this->forms->createNamedBuilder('move_'.str_replace('-', '', $workflow->getId()->toRfc4122()), FormType::class, null, [
            'action' => $this->generateUrl($this->routes().'move', ['id' => $workflow->getId()->toRfc4122()]),
        ])
            ->add('up', SubmitType::class, ['label' => '↑', 'attr' => ['class' => 'gv-btn gv-btn-sm', 'aria-label' => $this->translator->trans('admin.workflow.move_up')]])
            ->add('down', SubmitType::class, ['label' => '↓', 'attr' => ['class' => 'gv-btn gv-btn-sm', 'aria-label' => $this->translator->trans('admin.workflow.move_down')]])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function reuseForm(WorkflowVersion $version): FormInterface
    {
        return $this->forms->createNamedBuilder('reuse_'.str_replace('-', '', $version->getId()->toRfc4122()), FormType::class, null, [
            'action' => $this->generateUrl($this->routes().'reuse', ['id' => $version->getId()->toRfc4122()]),
        ])->getForm();
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function text(FormInterface $form, string $name): string
    {
        $value = $form->get($name)->getData();

        return \is_string($value) ? $value : '';
    }
}
