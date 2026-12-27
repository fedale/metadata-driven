<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Admin\UI\FormEditor;
use App\Module\Admin\UI\FormProposal;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormNodeDto;
use App\Module\Metadata\Contract\Dto\FormNodeMode;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\FormDefinitionNotFound;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
 * The forms of the no-code builder: each one is written in YAML, checked against
 * the objects when it is saved.
 */
#[Route('/admin/forms', name: 'admin_form_')]
final class AdminFormController extends AbstractController
{
    private const string EXAMPLE = <<<'YAML'
        label: User registration
        object: account
        fields: [username, email, password]     # optional: every field when omitted
        service_fields:                         # optional: checked, never stored
          - { name: terms, type: boolean, label: I accept the terms, required: true, ask: create }   # ask: always (default) or create
        layout: |                               # optional: {tokens} place the fields; sections are cards of their own
          <div class="md-columns"><fieldset><legend>Sign-in</legend>{username} {email}</fieldset><div>{password}</div></div>
          {terms}
        sections:
          - name: profile
            label: Profile
            object: profile
            via: account                        # relation field of profile pointing at account
            sections:
              - { name: phones, label: Phones, object: phone, via: profile, mode: many, min: 1, inline: true }
        YAML;

    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly MetadataManagerInterface $manager,
        private readonly FormFactoryInterface $forms,
        private readonly FormProposal $proposal,
        private readonly FormEditor $editor,
        private readonly AccessCheckerInterface $access,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messageTranslator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAdministrator();

        return $this->render('admin/forms.html.twig', ['forms' => $this->metadata->allForms()]);
    }

    /**
     * @param string $from what to start from, one of FormProposal::starts(); empty for the commented example
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[MapQueryParameter] string $from = ''): Response
    {
        $this->denyUnlessAdministrator();
        $proposed = '' === $from ? null : $this->proposal->propose($from) ?? throw $this->createNotFoundException(\sprintf('There is nothing to start a form from: "%s".', $from));
        $form = $this->definitionForm(null, $proposed)->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $name = $this->text($form, 'name');
            if ($this->metadata->hasForm($name)) {
                $form->get('name')->addError(new FormError($this->translator->trans('admin.form.exists', ['%name%' => $name])));
            } elseif ($this->save($form, $name)) {
                $this->addFlash('success', $this->translator->trans('admin.form.created', ['%name%' => $name]));

                return $this->redirectToRoute('admin_form_edit', ['form' => $name], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('admin/form_edit.html.twig', ['definition' => null, 'form' => $form, 'structure' => [], 'objects' => $this->objects(null), 'catalogue' => $this->editor->catalogue(), 'from' => $from, 'starts' => $this->proposal->starts()]);
    }

    #[Route('/{form}', name: 'edit', requirements: ['form' => '[a-z][a-z0-9_]*'], methods: ['GET', 'POST'])]
    public function edit(string $form, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->formOr404($form);
        $editor = $this->definitionForm($definition)->handleRequest($request);

        if ($editor->isSubmitted() && $editor->isValid() && $this->save($editor, $definition->name)) {
            $this->addFlash('success', $this->translator->trans('admin.form.saved'));

            return $this->redirectToRoute('admin_form_edit', ['form' => $definition->name], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/form_edit.html.twig', [
            'definition' => $definition,
            'form' => $editor,
            'structure' => $this->structure($definition->root),
            'objects' => $this->objects($definition->root),
            'catalogue' => $this->editor->catalogue(),
            'delete_form' => $this->deleteForm($definition)->createView(),
        ]);
    }

    #[Route('/{form}/delete', name: 'delete', requirements: ['form' => '[a-z][a-z0-9_]*'], methods: ['POST'])]
    public function delete(string $form, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->formOr404($form);
        $form = $this->deleteForm($definition)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->manager->deleteForm($definition->name);
                $this->addFlash('success', $this->translator->trans('admin.form.deleted', ['%name%' => $definition->name]));
            } catch (MetadataException $e) {
                $this->addFlash('error', $this->messageTranslator->trans($e->text()));
            }
        }

        return $this->redirectToRoute('admin_form_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * The nodes of the saved definition, depth first, each with what the page tells of it.
     *
     * @return list<array{depth: int, name: string, label: string, object: string, via: string|null, many: bool, min: int, max: int|null, fields: int, service: int}>
     */
    private function structure(FormNodeDto $node, int $depth = 0): array
    {
        $object = $this->metadata->hasObject($node->object) ? $this->metadata->getObject($node->object) : null;
        $rows = [[
            'depth' => $depth,
            'name' => $node->name,
            'label' => $node->label,
            'object' => $node->object,
            'via' => $node->via,
            'many' => FormNodeMode::Many === $node->mode,
            'min' => $node->min,
            'max' => $node->max,
            'fields' => null === $object ? \count($node->fields ?? []) : \count($node->fieldNames($object)),
            'service' => \count($node->serviceFields),
        ]];
        foreach ($node->sections as $section) {
            $rows = [...$rows, ...$this->structure($section, $depth + 1)];
        }

        return $rows;
    }

    /**
     * Every object, those the form writes first (in its order, each with the object of its
     * parent node and the fields it shows), then the others by name: each with its fields and
     * where its relation fields point, the "via" a section may take.
     *
     * @return array{used: list<array<string, mixed>>, others: list<array<string, mixed>>}
     */
    private function objects(?FormNodeDto $root): array
    {
        $used = [];
        $walk = function (FormNodeDto $node, ?string $parent) use (&$walk, &$used): void {
            if (!isset($used[$node->object]) && $this->metadata->hasObject($node->object)) {
                $object = $this->metadata->getObject($node->object);
                $used[$node->object] = ['parent' => $parent, 'shown' => $node->fieldNames($object)];
            }
            foreach ($node->sections as $section) {
                $walk($section, $node->object);
            }
        };
        if (null !== $root) {
            $walk($root, null);
        }

        $describe = static function (ObjectDefinitionDto $object, ?string $parent = null, array $shown = []): array {
            $relations = [];
            foreach ($object->fields as $name => $field) {
                $relation = $field->relation();
                if (null !== $relation) {
                    $relations[$name] = $relation->target;
                }
            }

            return [
                'name' => $object->name,
                'parent' => $parent,
                'fields' => array_keys($object->fields),
                'shown' => $shown,
                'relations' => $relations,
            ];
        };
        $all = $this->metadata->allObjects();
        $byName = [];
        foreach ($all as $object) {
            $byName[$object->name] = $object;
        }
        ksort($byName);

        $in = [];
        foreach ($used as $name => $info) {
            $in[] = $describe($byName[$name], $info['parent'], $info['shown']);
        }
        $others = [];
        foreach ($byName as $name => $object) {
            if (!isset($used[$name])) {
                $others[] = $describe($object);
            }
        }

        return ['used' => $in, 'others' => $others];
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function save(FormInterface $form, string $name): bool
    {
        try {
            $this->manager->saveForm($name, $this->text($form, 'definition'));

            return true;
        } catch (MetadataInputInvalid $e) {
            foreach ($e->errors as $input => $messages) {
                $target = $form->has($input) ? $form->get($input) : $form;
                foreach ($messages as $message) {
                    $target->addError(new FormError($this->messageTranslator->trans($message)));
                }
            }
        } catch (MetadataException $e) {
            $form->addError(new FormError($this->messageTranslator->trans($e->text())));
        }

        return false;
    }

    /**
     * The name is the identity of a form: set at creation only.
     *
     * @param array{name: string, definition: string}|null $proposed
     *
     * @return FormInterface<mixed>
     */
    private function definitionForm(?FormDefinitionDto $definition, ?array $proposed = null): FormInterface
    {
        $builder = $this->forms->createNamedBuilder('form_definition', FormType::class, [
            'name' => $proposed['name'] ?? null,
            'definition' => $definition->source ?? $proposed['definition'] ?? self::EXAMPLE,
        ]);
        if (null === $definition) {
            $builder->add('name', TextType::class, ['label' => 'admin.machine_name', 'help' => 'admin.form.name_help']);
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
    private function deleteForm(FormDefinitionDto $definition): FormInterface
    {
        return $this->forms->createNamedBuilder('delete_form', FormType::class, null, [
            'action' => $this->generateUrl('admin_form_delete', ['form' => $definition->name]),
        ])->getForm();
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? $value : '';
    }

    private function formOr404(string $name): FormDefinitionDto
    {
        try {
            return $this->metadata->getForm($name);
        } catch (FormDefinitionNotFound $e) {
            throw $this->createNotFoundException($e->getMessage(), $e);
        }
    }

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the forms.');
        }
    }
}
