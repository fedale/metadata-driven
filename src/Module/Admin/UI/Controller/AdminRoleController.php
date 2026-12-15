<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Admin\UI\PolicySummary;
use App\Module\Admin\UI\RoleEditability;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The roles of the workspace: which permissions each gives (docs/internal/tenant-admin-ui-plan.md,
 * part D). Who holds them is the members page's. A page each, under Roles & Permissions in the
 * admin's sidebar: Roles, Add role, Permissions (every permission, and the roles giving it).
 *
 * No way to more power, nor to take from those above:
 * - a role gets only permissions you hold;
 * - you edit a role only when you hold every permission it gives, and every member holding it
 *   holds nothing you couldn't give (AccessCheckerInterface::canGrant()); through the hierarchy
 *   too: the roles containing it count as it, and so do their holders;
 * - you delete a role only on top of that when no member holds it and no role contains it;
 * - the super admin role is never edited here, and the hierarchy (a role within a role) stays the
 *   console's (rbac:child:add): shown, left alone.
 */
#[Route('/admin/roles', name: 'admin_role_')]
final class AdminRoleController extends AbstractController
{
    private const string ROLE = 'ROLE_[A-Z0-9_]{1,59}';

    public function __construct(
        private readonly WorkspaceRolesInterface $roles,
        private readonly AccessCheckerInterface $access,
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly RoleEditability $editability,
        private readonly RecordPoliciesInterface $policies,
        private readonly PolicySummary $summaries,
    ) {
    }

    /**
     * The roles, what each gives and how many hold it: the first page of the roles.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAllowed();
        $rows = [];
        foreach ($this->roles->roles() as $role => $description) {
            $editable = $this->editability->isEditable($role);
            $rows[] = [
                'name' => $role,
                'description' => $description,
                'permissions' => array_map($this->permissionLabel(...), $this->roles->permissionsOf($role)),
                'roles' => $this->roles->childRolesOf($role),
                'holders' => \count($this->editability->holdersOf($role)),
                'editable' => $editable,
                'delete_form' => $editable && $this->isDeletable($role) ? $this->deleteForm($role)->createView() : null,
            ];
        }

        return $this->render('admin/roles.html.twig', ['rows' => $rows]);
    }

    /**
     * Every permission of the workspace, grouped as on a role's form, with its description and
     * the roles giving it (themselves, not through a role they contain).
     */
    #[Route('/permissions', name: 'permissions', methods: ['GET'])]
    public function permissions(): Response
    {
        $this->denyUnlessAllowed();
        $givenBy = [];
        foreach (array_keys($this->roles->roles()) as $role) {
            foreach ($this->roles->permissionsOf($role) as $permission) {
                $givenBy[$permission][] = $role;
            }
        }
        $groups = [];
        foreach ($this->roles->permissions() as $permission => $description) {
            $groups[$this->permissionGroup($permission)][] = [
                'name' => $permission,
                'label' => $this->permissionLabel($permission),
                'description' => $description,
                'roles' => $givenBy[$permission] ?? [],
            ];
        }
        ksort($groups);

        return $this->render('admin/role_permissions.html.twig', ['groups' => $groups]);
    }

    /**
     * A new role: its name, description and permissions, among those you hold.
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->denyUnlessAllowed();
        $new = $this->forms->createNamedBuilder('new_role', FormType::class)
            // The name without its ROLE_, which the page shows fixed before the input.
            ->add('name', TextType::class, ['label' => 'admin.roles.name', 'help' => 'admin.roles.name_help', 'attr' => ['maxlength' => 59, 'autocapitalize' => 'characters', 'spellcheck' => 'false']])
            ->add('description', TextType::class, ['label' => 'admin.roles.description', 'required' => false])
            ->add('permissions', ChoiceType::class, $this->permissionChoices(null))
            ->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                // In capitals, and without a ROLE_ typed or pasted anyway: the form shows it back
                // so, a name to correct included.
                $data = $event->getData();
                if (\is_array($data) && \is_string($data['name'] ?? null)) {
                    $data['name'] = preg_replace('/^ROLE_/', '', strtoupper(trim($data['name'])));
                    $event->setData($data);
                }
            })
            ->getForm()
            ->handleRequest($request);
        if ($new->isSubmitted() && $new->isValid()) {
            $name = 'ROLE_'.self::text($new, 'name');
            try {
                $this->roles->createRole($name, self::text($new, 'description') ?: null, self::list($new, 'permissions'));
                $this->addFlash('success', $this->translator->trans('admin.roles.created', ['%name%' => $name]));

                return $this->redirectToRoute('admin_role_index', [], Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $e) {
                $new->get('name')->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('admin/role_new.html.twig', [
            'new_form' => $new->createView(),
            'matrix' => $this->permissionMatrix(),
            // A form submitted and still here (a successful one redirected) is one to correct.
        ], new Response(status: $new->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{role}', name: 'edit', requirements: ['role' => self::ROLE], methods: ['GET', 'POST'])]
    public function edit(string $role, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $this->roleOr404($role);
        $this->denyUnlessEditable($role);
        $form = $this->forms->createNamedBuilder('role', FormType::class, ['permissions' => $this->roles->permissionsOf($role)])
            ->add('permissions', ChoiceType::class, $this->permissionChoices($role))
            // The custom cells turned to plain allow from their menu (role_matrix_controller.js):
            // "<object>.<action>" each, space separated.
            ->add('plain', HiddenType::class, ['required' => false])
            ->getForm()
            ->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // Only permissions you hold are choices: anything else is no valid submission.
            $this->roles->setPermissions($role, self::list($form, 'permissions'));
            foreach (preg_split('/\s+/', self::text($form, 'plain'), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $cell) {
                [$object, $action] = explode('.', $cell, 2) + [1 => ''];
                $recordAction = RecordAction::tryFrom($action);
                // As on the custom page: only an action you hold with no condition yourself.
                if (null !== $recordAction && $this->policies->holdsUnconditionally($object, $recordAction)) {
                    $this->policies->remove($role, $object, $recordAction);
                }
            }
            $this->addFlash('success', $this->translator->trans('admin.roles.saved', ['%name%' => $role]));

            return $this->redirectToRoute('admin_role_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/role_edit.html.twig', [
            'role' => $role,
            'roles' => $this->roles->childRolesOf($role),
            'form' => $form->createView(),
            'matrix' => $this->permissionMatrix($role),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{role}/delete', name: 'delete', requirements: ['role' => self::ROLE], methods: ['POST'])]
    public function delete(string $role, Request $request): Response
    {
        $this->denyUnlessAllowed();
        $this->roleOr404($role);
        $this->denyUnlessEditable($role);
        if (!$this->isDeletable($role)) {
            throw $this->createAccessDeniedException('Members hold this role, or another role contains it: neither changes from here.');
        }
        $form = $this->deleteForm($role)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->roles->deleteRole($role);
            $this->addFlash('success', $this->translator->trans('admin.roles.deleted', ['%name%' => $role]));
        }

        return $this->redirectToRoute('admin_role_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * The permissions you hold, the only ones a role gets here, grouped by object. A record
     * action you hold only with conditions is no choice either: giving it would give it plain,
     * more than you have. A role holding it already keeps it as a choice, to take it away.
     *
     * @return array<string, mixed> the options of a ChoiceType
     */
    private function permissionChoices(?string $role): array
    {
        $choices = [];
        $current = null === $role ? [] : $this->roles->permissionsOf($role);
        foreach (array_keys($this->roles->permissions()) as $permission) {
            if ($this->isOffered($permission, $current)) {
                $choices[$this->permissionGroup($permission)][$this->permissionLabel($permission)] = $permission;
            }
        }
        ksort($choices);

        return [
            'label' => 'admin.roles.permissions',
            'choices' => $choices,
            'choice_translation_domain' => false,
            'multiple' => true,
            'expanded' => true,
            'required' => false,
        ];
    }

    /**
     * How a role's form lays its permissions out: a row per object and a column per record
     * action, every object of the workspace (one whose permission you don't hold shows it denied,
     * not offered), then the other permissions you hold, grouped as in permissionChoices(). The
     * form stays the one ChoiceType: the template places each of its checkboxes by value.
     *
     * On an existing role's page, a cell also tells whether the role has conditions on it (its
     * policy, summed up for the tooltip) and where to set them, when you may: the custom cells.
     *
     * @return array{objects: list<array{label: string, cells: array<string, array{permission: string, label: string, policy: array{summary: string, invalid: bool}|null, conditional: bool, custom_url: string|null}>}>, groups: array<string, list<string>>}
     */
    private function permissionMatrix(?string $role = null): array
    {
        $policies = [];
        foreach (null === $role ? [] : $this->policies->ofRole($role) as $policy) {
            $policies[Permissions::record($policy->object, $policy->action)] = $policy;
        }
        $objects = [];
        $groups = [];
        foreach (array_keys($this->roles->permissions()) as $permission) {
            $object = self::objectOf($permission);
            if (null === $object) {
                if ($this->access->holds($permission)) {
                    $groups[$this->permissionGroup($permission)][] = $permission;
                }
                continue;
            }
            $objects[$object] ??= [
                'label' => $this->metadata->hasObject($object) ? $this->metadata->getObject($object)->labelPlural : $object,
                'cells' => [],
            ];
            $action = RecordAction::from(substr($permission, \strlen('record.'.$object.'.')));
            $policy = $policies[$permission] ?? null;
            $objects[$object]['cells'][$action->value] = [
                'permission' => $permission,
                'label' => $this->permissionLabel($permission),
                'policy' => null === $policy || !$this->metadata->hasObject($object) ? null : $this->summaries->of($policy, $this->metadata->getObject($object)),
                // Held, but only with conditions: a greyed cell says so.
                'conditional' => $this->access->holds($permission) && !$this->policies->holdsUnconditionally($object, $action),
                'custom_url' => null !== $role && $this->metadata->hasObject($object) && $this->policies->holdsUnconditionally($object, $action)
                    ? $this->generateUrl('admin_role_policy', ['role' => $role, 'object' => $object, 'action' => $action->value])
                    : null,
            ];
        }
        uasort($objects, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        ksort($groups);

        return ['objects' => array_values($objects), 'groups' => $groups];
    }

    /**
     * Whether a role's form offers the permission: one you hold, and for a record action one you
     * hold with no condition yourself, or one the role holds already.
     *
     * @param list<string> $current the role's permissions now
     */
    private function isOffered(string $permission, array $current): bool
    {
        if (!$this->access->holds($permission)) {
            return false;
        }
        $object = self::objectOf($permission);
        if (null === $object || \in_array($permission, $current, true)) {
            return true;
        }

        return $this->policies->holdsUnconditionally($object, RecordAction::from(substr($permission, \strlen('record.'.$object.'.'))));
    }

    /** @var array<string, string|null>|null the permissions' descriptions, read once */
    private ?array $descriptions = null;

    private function permissionGroup(string $permission): string
    {
        // A field's permissions under its object.
        $object = self::objectOf($permission) ?? Permissions::fieldOf($permission)[0] ?? null;
        if (null !== Permissions::workflowOf($permission)) {
            return $this->translator->trans('admin.roles.workflows');
        }

        return null === $object
            ? $this->translator->trans('admin.roles.administration')
            : ($this->metadata->hasObject($object) ? $this->metadata->getObject($object)->labelPlural : $object);
    }

    private function permissionLabel(string $permission): string
    {
        $object = self::objectOf($permission);
        if (null !== $object) {
            $action = substr($permission, \strlen('record.'.$object.'.'));
            $text = $this->translator->trans('admin.roles.action.'.$action);

            return $this->metadata->hasObject($object) ? $this->metadata->getObject($object)->labelPlural.': '.$text : $object.': '.$text;
        }
        $field = Permissions::fieldOf($permission);
        if (null !== $field) {
            [$objectName, $fieldName, $action] = $field;
            $definition = $this->metadata->hasObject($objectName) ? $this->metadata->getObject($objectName) : null;

            return $this->translator->trans('admin.roles.field', [
                '%object%' => $definition->labelPlural ?? $objectName,
                '%field%' => null !== $definition && $definition->hasField($fieldName) ? $definition->field($fieldName)->label : $fieldName,
                '%action%' => $this->translator->trans('admin.roles.field_action.'.$action->value),
            ]);
        }
        if (null !== Permissions::workflowOf($permission)) {
            // Its description: the workflow's name when it was made.
            return $this->translator->trans('admin.roles.run_workflow', ['%name%' => ($this->descriptions ??= $this->roles->permissions())[$permission] ?? $permission]);
        }
        $key = 'admin.roles.permission.'.str_replace('.', '_', $permission);
        $text = $this->translator->trans($key);

        return $text === $key ? $permission : $text;
    }

    /**
     * The object of a record permission (record.<object>.<action>), null for the others.
     */
    private static function objectOf(string $permission): ?string
    {
        return 1 === preg_match('/^record\.([a-z][a-z0-9_]*)\.(read|create|update|delete|share)$/', $permission, $match) ? $match[1] : null;
    }

    /**
     * No one holds it, and no role contains it: deleting it would change that role.
     */
    private function isDeletable(string $role): bool
    {
        return [] === $this->editability->holdersOf($role) && [] === $this->roles->rolesContaining($role);
    }

    private function denyUnlessEditable(string $role): void
    {
        if (!$this->editability->isEditable($role)) {
            throw $this->createAccessDeniedException('This role gives, or is held by someone holding, more than you do: another admin changes it.');
        }
    }

    private function roleOr404(string $role): void
    {
        if (!\array_key_exists($role, $this->roles->roles())) {
            throw $this->createNotFoundException(\sprintf('No role "%s".', $role));
        }
    }

    private function denyUnlessAllowed(): void
    {
        if (!$this->access->canManageRoles()) {
            throw $this->createAccessDeniedException('No permission to manage the roles.');
        }
    }

    /**
     * @return FormInterface<mixed>
     */
    private function deleteForm(string $role): FormInterface
    {
        return $this->forms->createNamedBuilder('delete_'.strtolower($role), FormType::class, null, [
            'action' => $this->generateUrl('admin_role_delete', ['role' => $role]),
        ])->getForm();
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? trim($value) : '';
    }

    /**
     * @param FormInterface<mixed> $form
     *
     * @return list<string>
     */
    private static function list(FormInterface $form, string $child): array
    {
        return array_values(array_filter((array) $form->get($child)->getData(), \is_string(...)));
    }
}
