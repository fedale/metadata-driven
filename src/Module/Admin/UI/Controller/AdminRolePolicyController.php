<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Policy\PolicyPart;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleEditabilityInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Admin\UI\PolicySummary;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\RecordRuleSchemaInterface;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\Rule;
use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\UI\Form\RuleType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The custom cell of a role's permission grid: the conditions the role puts on one action on one
 * object's records (docs/access.md, "Conditional permissions"). The rows it reaches (a rule), the
 * fields, what the values written must match, and the values a write gives fields: each where
 * its action has it (PolicyPart). Saving gives the role the permission too; "Remove the
 * conditions" leaves it allowed every row and field.
 *
 * Only for an action you hold with no condition yourself (RecordPoliciesInterface
 * ::holdsUnconditionally()), on a role you may edit (RoleEditability). The conditions apply
 * on reads (FieldAccess::scope()) and writes (RecordWritePolicies); Share's are stored only,
 * as records can't be shared yet, and the page says so.
 */
#[Route('/admin/roles/{role}/permissions/{object}/{action}', requirements: ['role' => 'ROLE_[A-Z0-9_]{1,59}', 'object' => '[a-z][a-z0-9_]*', 'action' => 'read|create|update|delete|share'])]
final class AdminRolePolicyController extends AbstractController
{
    public function __construct(
        private readonly WorkspaceRolesInterface $roles,
        private readonly AccessCheckerInterface $access,
        private readonly RecordPoliciesInterface $policies,
        private readonly RecordRuleSchemaInterface $schemas,
        private readonly RoleEditabilityInterface $editability,
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'admin_role_policy', methods: ['GET', 'POST'])]
    public function edit(string $role, string $object, string $action, Request $request): Response
    {
        [$definition, $recordAction] = $this->allowed($role, $object, $action);
        $policy = $this->policies->find($role, $object, $recordAction);
        $parts = PolicyPart::of($recordAction);
        $schema = $this->schemas->of($definition);
        $form = $this->form($definition, $recordAction, $parts, $schema, $policy)->handleRequest($request);

        // The presets are read on every submission, for their errors to show with the others.
        $presets = $form->isSubmitted() ? $this->presets($form, $schema) : [];
        if ($form->isSubmitted() && $form->isValid()) {
            $this->policies->save(new RecordPolicy(
                $role,
                $object,
                $recordAction,
                \in_array(PolicyPart::ItemRule, $parts, true) ? self::rule($form, 'item_rule') : null,
                \in_array(PolicyPart::Fields, $parts, true) ? $this->fields($form, $definition, $recordAction) : null,
                \in_array(PolicyPart::Validation, $parts, true) ? self::rule($form, 'validation') : null,
                $presets,
            ));
            $this->addFlash('success', $this->translator->trans('admin.roles.policy.saved', ['%role%' => $role, '%permission%' => $this->title($definition, $recordAction)]));

            return $this->redirectToRoute('admin_role_edit', ['role' => $role], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/role_policy.html.twig', [
            'role' => $role,
            'object' => $definition,
            'action' => $recordAction->value,
            'title' => $this->title($definition, $recordAction),
            'form' => $form->createView(),
            'parts' => array_map(static fn (PolicyPart $part): string => $part->value, $parts),
            'variables' => array_keys($schema->variables),
            'custom' => null !== $policy,
            'remove_url' => $this->generateUrl('admin_role_policy_remove', ['role' => $role, 'object' => $object, 'action' => $action]),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * Back to plain allow: the role keeps the permission, every row and field.
     */
    #[Route('/remove', name: 'admin_role_policy_remove', methods: ['POST'])]
    public function remove(string $role, string $object, string $action, Request $request): Response
    {
        [$definition, $recordAction] = $this->allowed($role, $object, $action);
        if (!$this->isCsrfTokenValid('remove_policy_'.$role.'_'.$object.'_'.$action, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('The form expired.');
        }
        $this->policies->remove($role, $object, $recordAction);
        $this->addFlash('success', $this->translator->trans('admin.roles.policy.removed', ['%role%' => $role, '%permission%' => $this->title($definition, $recordAction)]));

        return $this->redirectToRoute('admin_role_edit', ['role' => $role], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return array{ObjectDefinitionDto, RecordAction}
     */
    private function allowed(string $role, string $object, string $action): array
    {
        if (!$this->access->canManageRoles()) {
            throw $this->createAccessDeniedException('No permission to manage the roles.');
        }
        if (!\array_key_exists($role, $this->roles->roles(null))) {
            throw $this->createNotFoundException(\sprintf('No role "%s".', $role));
        }
        if (!$this->metadata->hasObject($object)) {
            throw $this->createNotFoundException(\sprintf('No object "%s".', $object));
        }
        if (!$this->editability->isEditable($role)) {
            throw $this->createAccessDeniedException('This role gives, or is held by someone holding, more than you do: another admin changes it.');
        }
        $recordAction = RecordAction::from($action);
        if (!$this->policies->holdsUnconditionally($object, $recordAction)) {
            throw $this->createAccessDeniedException('Only an action you hold with no condition yourself is given here, plain or with conditions.');
        }

        return [$this->metadata->getObject($object), $recordAction];
    }

    /**
     * @param list<PolicyPart> $parts
     *
     * @return FormInterface<mixed>
     */
    private function form(ObjectDefinitionDto $object, RecordAction $action, array $parts, RuleSchema $schema, ?RecordPolicy $policy): FormInterface
    {
        $fields = $this->fieldChoices($object, $action);
        $builder = $this->forms->createNamedBuilder('policy', FormType::class, [
            'item_rule' => $policy?->itemRule,
            'fields' => $policy->fields ?? array_values($fields),
            'validation' => $policy?->validation,
        ]);
        if (\in_array(PolicyPart::ItemRule, $parts, true)) {
            $builder->add('item_rule', RuleType::class, ['label' => 'admin.roles.policy.item_rule', 'help' => 'admin.roles.policy.item_rule_help', 'schema' => PolicySummary::forRows($schema)]);
        }
        if (\in_array(PolicyPart::Fields, $parts, true)) {
            $builder->add('fields', ChoiceType::class, [
                'label' => 'admin.roles.policy.fields_label',
                'help' => 'admin.roles.policy.fields_help',
                'choices' => $fields,
                'choice_translation_domain' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ]);
        }
        if (\in_array(PolicyPart::Validation, $parts, true)) {
            $builder->add('validation', RuleType::class, ['label' => 'admin.roles.policy.validation_label', 'help' => 'admin.roles.policy.validation_help', 'schema' => $schema]);
        }
        if (\in_array(PolicyPart::Presets, $parts, true)) {
            $presets = $builder->create('presets', FormType::class, ['label' => 'admin.roles.policy.presets_label', 'help' => 'admin.roles.policy.presets_help']);
            foreach ($this->writable($object) as $name => $label) {
                $presets->add($name, TextType::class, [
                    'label' => $label,
                    'translation_domain' => false,
                    'required' => false,
                    'data' => PolicySummary::presetText($policy?->presets[$name] ?? null),
                    'attr' => ['list' => 'policy-variables', 'autocomplete' => 'off'],
                ]);
            }
            $builder->add($presets);
        }

        return $builder->getForm();
    }

    /**
     * The fields the action may reach, label => name: every field to read; those holding a value
     * of their own to write (not a formula's, not a rollup's).
     *
     * @return array<string, string>
     */
    private function fieldChoices(ObjectDefinitionDto $object, RecordAction $action): array
    {
        if (RecordAction::Read !== $action) {
            return array_flip($this->writable($object));
        }
        $choices = [];
        foreach ($object->fields as $field) {
            $choices[$field->label] = $field->name;
        }

        return $choices;
    }

    /**
     * @return array<string, string> name => label
     */
    private function writable(ObjectDefinitionDto $object): array
    {
        $fields = [];
        foreach ($object->fields as $field) {
            if (!$field->isComputed() && null === $field->rollup()) {
                $fields[$field->name] = $field->label;
            }
        }

        return $fields;
    }

    /**
     * The fields ticked; null when all are, which then include those added later.
     *
     * @param FormInterface<mixed> $form
     *
     * @return list<string>|null
     */
    private function fields(FormInterface $form, ObjectDefinitionDto $object, RecordAction $action): ?array
    {
        $ticked = $form->get('fields')->getData();
        $ticked = \is_array($ticked) ? array_values(array_filter($ticked, \is_string(...))) : [];
        $all = array_values($this->fieldChoices($object, $action));

        return [] === array_diff($all, $ticked) ? null : $ticked;
    }

    /**
     * The presets typed: a variable as $NAME (one the rules know), anything else as the value
     * itself, read as its field's type when it is written (phase 5); an empty input sets none.
     *
     * @param FormInterface<mixed> $form
     *
     * @return array<string, mixed>
     */
    private function presets(FormInterface $form, RuleSchema $schema): array
    {
        if (!$form->has('presets')) {
            return [];
        }
        $presets = [];
        foreach ($form->get('presets') as $name => $input) {
            $text = $input->getData();
            $text = \is_string($text) ? trim($text) : '';
            if ('' === $text) {
                continue;
            }
            if (str_starts_with($text, '$')) {
                $variable = substr($text, 1);
                if (!isset($schema->variables[$variable])) {
                    $input->addError(new FormError($this->translator->trans('admin.roles.policy.unknown_variable', ['%variable%' => $text])));
                    continue;
                }
                $presets[(string) $name] = Reference::variable($variable);
                continue;
            }
            $presets[(string) $name] = $text;
        }

        return $presets;
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function rule(FormInterface $form, string $child): ?Rule
    {
        $rule = $form->get($child)->getData();

        return $rule instanceof Rule ? $rule : null;
    }

    private function title(ObjectDefinitionDto $object, RecordAction $action): string
    {
        return $object->labelPlural.': '.$this->translator->trans('admin.roles.column.'.$action->value);
    }
}
