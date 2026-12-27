<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Admin\UI\Form\FieldSettingsForm;
use App\Module\Admin\UI\Form\LifecycleForms;
use App\Module\Admin\UI\FormProposal;
use App\Module\Admin\UI\FormViewEditor;
use App\Module\Admin\UI\GridViewEditor;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\Exception\UnknownFieldType;
use App\Module\FieldType\Contract\FieldTypeInterface;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\FieldType\Contract\FormulaPreviewInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\SystemColumn;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\InvalidFieldSettings;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\SearchHandlerCatalogInterface;
use App\Module\Record\Contract\RecordCounterInterface;
use App\Module\Schema\Contract\DatabaseTablesInterface;
use App\Module\Schema\Contract\SchemaSynchronizerInterface;
use App\Shared\Message\MessageTranslator;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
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
use Symfony\Component\Routing\Requirement\EnumRequirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The no-code builder: objects, fields, labels, search, views and the state of the tables.
 *
 * Every change goes through MetadataManagerInterface, which applies the matching DDL in the
 * same transaction. Open to everyone until access control arrives.
 *
 * Labels, help texts and placeholders are keys of translations/messages.*.yaml, translated by
 * the form theme; texts put together here (a flash, a help listing values) are translated here.
 */
#[Route('/admin', name: 'admin_')]
final class AdminController extends AbstractController
{
    /** An object's admin pages (templates/admin/object/), by name: their routes. */
    private const array OBJECT_PAGES = [
        'fields' => 'admin_object_show',
        'views' => 'admin_object_views',
        'label_search' => 'admin_object_label_search',
        'other' => 'admin_object_other',
    ];
    private const array TYPE_ORDER = ['text', 'number', 'date', 'time', 'boolean', 'select', 'tags', 'email', 'tel', 'url', 'color', 'country', 'language', 'currency', 'password', 'file', 'relation'];
    /** Shown in an empty form view: groups of fields side by side. */
    private const string FORM_VIEW_EXAMPLE = <<<'HTML'
        <div class="md-columns">
            <fieldset><legend>Person</legend> {first_name} {last_name}</fieldset>
            <fieldset><legend>Contacts</legend> {email} {city}</fieldset>
        </div>
        HTML;

    private const string GRID_VIEW_EXAMPLE = <<<'YAML'
        columns:
          - title
          - { field: summary, renderer: truncate, options: { length: 60 } }
          - { name: author, label: Author, template: '{firstname} {lastname}' }
          - { field: created, hidden: true }
        sort: { title: asc }
        page_size: 50
        YAML;

    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly MetadataManagerInterface $manager,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly SearchHandlerCatalogInterface $searchHandlers,
        private readonly SchemaSynchronizerInterface $schema,
        private readonly FieldSettingsForm $settingsForm,
        private readonly FormFactoryInterface $forms,
        private readonly AccessCheckerInterface $access,
        private readonly LifecycleForms $lifecycle,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messageTranslator,
        private readonly DatabaseTablesInterface $tables,
        private readonly CurrentWorkspace $workspace,
        private readonly FormulaPreviewInterface $formulaPreview,
        private readonly WorkspaceRolesInterface $roles,
        private readonly RecordCounterInterface $records,
        private readonly GridViewEditor $gridEditor,
        private readonly FormViewEditor $formEditor,
    ) {
    }

    /**
     * The admin's entry point, the top bar's Manage: the objects' list for now. Links name this
     * route, not the list's, so the first page can change without touching them.
     */
    #[Route('', name: 'home', methods: ['GET'])]
    public function home(): Response
    {
        $this->denyUnlessAdministrator();

        return $this->redirectToRoute('admin_index');
    }

    /**
     * The objects' list. Its route outranks /admin/objects/{object} (a redirect to an object's
     * fields): an object named "list" is still reached at /admin/objects/list/fields.
     */
    #[Route('/objects/list', name: 'index', methods: ['GET'], priority: 1)]
    public function index(): Response
    {
        $this->denyUnlessAdministrator();

        $archived = [];
        foreach ($this->metadata->archivedObjects() as $name => $object) {
            $archived[$name] = ['object' => $object, 'restore_form' => $this->lifecycle->button('restore', $this->generateUrl('admin_object_restore', ['object' => $name]))->createView()];
        }

        // How many records each object holds, linked to its grid.
        $counts = [];
        foreach ($this->metadata->allObjects() as $object) {
            $counts[$object->name] = $this->records->count($object->name);
        }

        return $this->render('admin/index.html.twig', ['objects' => $this->metadata->allObjects(), 'record_counts' => $counts, 'archived' => $archived, 'tables' => $this->tables->unmanaged(), 'data_schema' => $this->workspace->dataSchema()]);
    }

    #[Route('/objects/new', name: 'object_new', methods: ['GET', 'POST'])]
    public function newObject(Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $form = $this->forms->createNamedBuilder('object')
            ->add('name', TextType::class, ['label' => 'admin.machine_name', 'help' => 'admin.object.name_help'])
            ->add('labelSingular', TextType::class, ['label' => 'admin.object.singular_label'])
            ->add('labelPlural', TextType::class, ['label' => 'admin.object.plural_label'])
            ->add('keyType', EnumType::class, [
                'class' => KeyType::class,
                'label' => 'admin.object.key_type',
                'help' => 'admin.object.key_type_help',
                'choice_label' => static fn (KeyType $type): string => 'admin.object.key.'.$type->value,
                'data' => KeyType::Uuid,
                'expanded' => true,
            ])
            ->getForm()
            ->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $name = $this->text($form, 'name');
            $keyType = $form->get('keyType')->getData();
            $done = $this->apply($form, fn () => $this->manager->createObject($name, $this->text($form, 'labelSingular'), $this->text($form, 'labelPlural'), keyType: $keyType instanceof KeyType ? $keyType : KeyType::Uuid));
            if ($done) {
                $this->addFlash('success', $this->translator->trans('admin.object.created', ['%name%' => $name]));

                return $this->redirectToRoute('admin_object_show', ['object' => $name], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('admin/object_new.html.twig', ['form' => $form]);
    }

    /**
     * The object's admin pages start with its fields; kept for the links made before they split.
     */
    #[Route('/objects/{object}', name: 'object', methods: ['GET'])]
    public function object(string $object): Response
    {
        $this->denyUnlessAdministrator();

        return $this->redirectToRoute('admin_object_show', ['object' => $this->objectOr404($object)->name]);
    }

    #[Route('/objects/{object}/fields', name: 'object_show', methods: ['GET'])]
    public function objectFields(string $object): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);

        return $this->objectPage($definition, 'fields', [
            'types' => $this->fieldTypes->all(),
            // Listed after the system fields, at the bottom: the table has them, no field does.
            'system_columns' => SystemColumn::names(),
            'incoming' => [...$this->metadata->incomingRelations($definition->name), ...$this->metadata->incomingManyToMany($definition->name)],
            'archived_fields' => array_map(
                fn (FieldDefinitionDto $field): array => ['field' => $field, 'restore_form' => $this->lifecycle->button('restore', $this->generateUrl('admin_field_restore', ['object' => $definition->name, 'field' => $field->name]))->createView()],
                $definition->archivedFields,
            ),
        ]);
    }

    #[Route('/objects/{object}/views', name: 'object_views', methods: ['GET'])]
    public function objectViews(string $object): Response
    {
        $this->denyUnlessAdministrator();

        return $this->objectPage($this->objectOr404($object), 'views', []);
    }

    #[Route('/objects/{object}/label-search', name: 'object_label_search', methods: ['GET'])]
    public function objectLabelSearch(string $object): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);

        return $this->objectPage($definition, 'label_search', [
            'labels_form' => $this->labelsForm($definition)->createView(),
            'label_field_form' => $this->labelFieldForm($definition)->createView(),
            'search_form' => $this->searchForm($definition)->createView(),
        ]);
    }

    #[Route('/objects/{object}/other', name: 'object_other', methods: ['GET'])]
    public function objectOther(string $object): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);

        return $this->objectPage($definition, 'other', [
            'plan' => $this->schema->plan($definition->name),
            'unique_together' => array_map(
                fn (array $set): array => [
                    'labels' => array_map(static fn (string $field): string => $definition->field($field)->label, $set),
                    'remove_form' => $this->lifecycle->button('unique_remove', $this->generateUrl('admin_object_unique_remove', ['object' => $definition->name, 'fields' => implode(',', $set)]))->createView(),
                ],
                $definition->uniqueTogether,
            ),
            'unique_form' => $this->uniqueTogetherForm($definition)->createView(),
            'sync_form' => $this->actionForm('sync', 'admin_object_sync', $definition)->createView(),
            'rename_form' => $this->lifecycle->rename($this->generateUrl('admin_object_rename', ['object' => $definition->name]), $definition->name, 'admin.object.rename_help')->createView(),
            'archive_form' => $this->lifecycle->button('archive', $this->generateUrl('admin_object_archive', ['object' => $definition->name]))->createView(),
        ]);
    }

    #[Route('/objects/{object}/labels', name: 'object_labels', methods: ['POST'])]
    public function relabelObject(string $object, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $form = $this->labelsForm($definition)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->applyAndFlash(
                fn () => $this->manager->relabelObject($definition->name, $this->text($form, 'labelSingular'), $this->text($form, 'labelPlural')),
                $this->translator->trans('admin.object.labels_saved'),
            );
        }

        return $this->backToObject($definition, 'label_search');
    }

    #[Route('/objects/{object}/label-field', name: 'object_label_field', methods: ['POST'])]
    public function configureLabel(string $object, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $form = $this->labelFieldForm($definition)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $field = $form->get('field')->getData();
            $this->applyAndFlash(
                fn () => $this->manager->configureLabel($definition->name, \is_string($field) ? $field : null),
                $this->translator->trans('admin.object.record_label_saved'),
            );
        }

        return $this->backToObject($definition, 'label_search');
    }

    #[Route('/objects/{object}/search', name: 'object_search', methods: ['POST'])]
    public function configureSearch(string $object, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $form = $this->searchForm($definition)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $handler = $form->get('handler')->getData();
            $fields = $form->get('fields')->getData();
            $this->applyAndFlash(
                fn () => $this->manager->configureSearch(
                    $definition->name,
                    \is_string($handler) ? $handler : null,
                    // No field ticked means "the default fields".
                    \is_array($fields) && [] !== $fields ? array_values(array_filter($fields, is_string(...))) : null,
                ),
                $this->translator->trans('admin.object.search_saved'),
            );
        }

        return $this->backToObject($definition, 'label_search');
    }

    #[Route('/objects/{object}/unique', name: 'object_unique', methods: ['POST'])]
    public function addUniqueTogether(string $object, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $form = $this->uniqueTogetherForm($definition)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $fields = $form->get('fields')->getData();
            $this->applyAndFlash(
                fn () => $this->manager->addUniqueTogether($definition->name, \is_array($fields) ? array_values(array_filter($fields, is_string(...))) : []),
                $this->translator->trans('admin.object.unique_added'),
            );
        }

        return $this->backToObject($definition, 'other');
    }

    #[Route('/objects/{object}/unique/{fields}/remove', name: 'object_unique_remove', requirements: ['fields' => '[a-z0-9_]+(,[a-z0-9_]+)+'], methods: ['POST'])]
    public function removeUniqueTogether(string $object, string $fields, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $form = $this->lifecycle->button('unique_remove', $this->generateUrl('admin_object_unique_remove', ['object' => $definition->name, 'fields' => $fields]))->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->applyAndFlash(
                fn () => $this->manager->removeUniqueTogether($definition->name, explode(',', $fields)),
                $this->translator->trans('admin.object.unique_removed'),
            );
        }

        return $this->backToObject($definition, 'other');
    }

    /**
     * Applies the non-destructive changes the table is missing (destructive ones stay a
     * console decision: schema:sync --allow-destructive).
     */
    #[Route('/objects/{object}/sync', name: 'object_sync', methods: ['POST'])]
    public function synchronize(string $object, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $form = $this->actionForm('sync', 'admin_object_sync', $definition)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $plan = $this->schema->synchronize($definition->name);
            $this->addFlash('success', $plan->isEmpty()
                ? $this->translator->trans('admin.object.table_up_to_date')
                : $this->translator->trans('admin.object.table_synced', ['%count%' => \count($plan->statements)]));
        }

        return $this->backToObject($definition, 'other');
    }

    #[Route('/objects/{object}/fields/new', name: 'field_type', methods: ['GET'])]
    public function chooseFieldType(string $object): Response
    {
        $this->denyUnlessAdministrator();
        // The common types first; any other (a type added later) after them.
        $types = $this->fieldTypes->all();
        $ordered = array_merge(array_flip(array_intersect(self::TYPE_ORDER, array_keys($types))), $types);

        return $this->render('admin/field_type.html.twig', [
            'object' => $this->objectOr404($object),
            'types' => $ordered,
        ]);
    }

    #[Route('/objects/{object}/fields/new/{type}', name: 'field_new', methods: ['GET', 'POST'])]
    public function newField(string $object, string $type, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $fieldType = $this->fieldTypeOr404($type);

        $builder = $this->forms->createNamedBuilder('field')
            ->add('name', TextType::class, ['label' => 'admin.machine_name', 'help' => 'admin.field.name_help'])
            ->add('label', TextType::class, ['label' => 'admin.label'])
            ->add('required', CheckboxType::class, ['label' => 'admin.field.required', 'required' => false])
            ->add('unique', CheckboxType::class, ['label' => 'admin.field.unique', 'required' => false, 'help' => 'admin.field.unique_help']);
        $this->settingsForm->add($builder, $fieldType);
        $form = $builder->getForm()->handleRequest($request);

        // A formula's "Check": tried on the first records, nothing saved.
        $check = null;
        if ($form->isSubmitted() && $form->isValid() && $fieldType->isComputed() && $request->request->has('check')) {
            $check = $this->checkFormula($definition, $this->text($form, 'name'), $this->settingsForm->data($form));
        } elseif ($form->isSubmitted() && $form->isValid()) {
            $name = $this->text($form, 'name');
            $done = $this->apply($form, fn () => $this->manager->createField(
                $definition->name,
                $name,
                $fieldType->name(),
                $this->text($form, 'label'),
                true === $form->get('required')->getData(),
                true === $form->get('unique')->getData(),
                $this->settingsForm->data($form),
            ));
            if ($done) {
                $this->addFlash('success', $this->translator->trans('admin.field.created', ['%name%' => $name]));

                return $this->backToObject($definition, 'fields');
            }
        }

        return $this->render('admin/field_new.html.twig', ['object' => $definition, 'type' => $fieldType, 'form' => $form, 'formula_check' => $check]);
    }

    #[Route('/objects/{object}/fields/{field}', name: 'field_edit', methods: ['GET', 'POST'])]
    public function editField(string $object, string $field, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        if (!$definition->hasField($field)) {
            throw $this->createNotFoundException(\sprintf('Object "%s" has no field "%s".', $object, $field));
        }
        $fieldDefinition = $definition->field($field);

        $form = $this->labelForm($fieldDefinition)->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($this->apply($form, fn () => $this->manager->relabelField($definition->name, $field, $this->text($form, 'label')))) {
                $this->addFlash('success', $this->translator->trans('admin.field.saved'));

                return $this->backToObject($definition, 'fields');
            }
        }

        return $this->fieldPage($definition, $fieldDefinition, $request->query->getString('tab'), ['general' => $form]);
    }

    /**
     * Saves one part of a field's settings, ?part=validation (those deciding which values are
     * accepted) or the others: the settings left out keep their value.
     */
    #[Route('/objects/{object}/fields/{field}/settings', name: 'field_settings', methods: ['POST'])]
    public function configureFieldSettings(string $object, string $field, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        if (!$definition->hasField($field)) {
            throw $this->createNotFoundException(\sprintf('Object "%s" has no field "%s".', $object, $field));
        }
        $fieldDefinition = $definition->field($field);
        $part = 'validation' === $request->query->getString('part') ? 'validation' : 'settings';
        $form = $this->fieldSettingsForm($definition, $fieldDefinition, $part)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $fieldDefinition->isComputed() && $request->request->has('check')) {
            $settings = array_filter($this->settingsForm->dataForUpdate($form), static fn (mixed $value): bool => null !== $value) + $fieldDefinition->settings;

            return $this->fieldPage($definition, $fieldDefinition, $part, [$part => $form], $this->checkFormula($definition, $field, $settings));
        }
        if ($form->isSubmitted() && $form->isValid()
            && $this->apply($form, fn () => $this->manager->configureFieldSettings($definition->name, $field, $this->settingsForm->dataForUpdate($form)))) {
            $this->addFlash('success', $this->translator->trans('admin.field.settings_saved'));

            return $this->redirectToRoute('admin_field_edit', ['object' => $definition->name, 'field' => $field, 'tab' => $part], Response::HTTP_SEE_OTHER);
        }

        // Refused: the page again, with the errors next to the settings.
        return $this->fieldPage($definition, $fieldDefinition, $part, [$part => $form]);
    }

    /**
     * The page of a field, one of the object's pages: its parts (general, validation, settings,
     * condition, access, advanced) are tabs, buttons over the content, one shown at a time
     * (?tab=<name>); each part is a form of its own, and comes back to its tab.
     *
     * @param string                                                      $tab          the tab shown; the first when it isn't one of the field's
     * @param array<string, FormInterface<mixed>>                         $forms        the submitted form of a part ("general", "validation",
     *                                                                                  "settings"), to show with its errors; the others are made
     * @param array{errors: list<string>, values: list<string|null>}|null $formulaCheck a formula's "Check"
     */
    private function fieldPage(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $tab, array $forms = [], ?array $formulaCheck = null): Response
    {
        $labelForm = $forms['general'] ?? $this->labelForm($field);
        $validationForm = $forms['validation'] ?? $this->fieldSettingsForm($object, $field, 'validation');
        $settingsForm = $forms['settings'] ?? $this->fieldSettingsForm($object, $field, 'settings');
        // A system field is everyone's: neither restricted, renamed nor archived. A type without
        // settings of a part has no tab for it; Validation always has the field's rules.
        $tabs = array_keys(array_filter([
            'general' => true,
            'validation' => true,
            'settings' => \count($settingsForm->get('settings')) > 0,
            'condition' => true,
            'access' => !$field->isSystem,
            'advanced' => !$field->isSystem,
        ]));

        return $this->render('admin/field_edit.html.twig', [
            'current' => 'fields',
            'tabs' => $tabs,
            'tab' => \in_array($tab, $tabs, true) ? $tab : $tabs[0],
            'formula_check' => $formulaCheck,
            'object' => $object,
            'field' => $field,
            'type' => $this->fieldTypes->get($field->type),
            'form' => $labelForm,
            'validation_form' => $validationForm,
            'condition_form' => $this->conditionForm($object, $field)->createView(),
            'rules_form' => $this->rulesForm($object, $field)->createView(),
            'restriction_form' => $this->restrictionForm($object, $field)->createView(),
            'access' => $this->access($object, $field),
            'role_access' => $field->isSystem ? [] : $this->roleAccess($object, $field),
            // A FormInterface: render() answers 422 when it was submitted and refused.
            'settings_form' => $settingsForm,
            'rename_form' => $this->lifecycle->rename($this->generateUrl('admin_field_rename', ['object' => $object->name, 'field' => $field->name]), $field->name, 'admin.field.rename_help')->createView(),
            'archive_form' => $this->lifecycle->button('archive', $this->generateUrl('admin_field_archive', ['object' => $object->name, 'field' => $field->name]))->createView(),
        ]);
    }

    /**
     * A formula tried on the first records of its object: its errors, in the user's language, or
     * its values.
     *
     * @param array<string, mixed> $settings
     *
     * @return array{errors: list<string>, values: list<string|null>}
     */
    private function checkFormula(ObjectDefinitionDto $object, string $fieldName, array $settings): array
    {
        $preview = $this->formulaPreview->preview($object, '' === $fieldName ? '_new' : $fieldName, $settings);

        return ['errors' => array_map($this->messageTranslator->trans(...), $preview['errors']), 'values' => $preview['values']];
    }

    /**
     * @return FormInterface<mixed>
     */
    private function labelForm(FieldDefinitionDto $field): FormInterface
    {
        return $this->forms->createNamedBuilder('field', FormType::class, ['label' => $field->label])
            ->add('label', TextType::class, ['label' => 'admin.label'])
            ->getForm();
    }

    #[Route('/objects/{object}/fields/{field}/condition', name: 'field_condition', methods: ['POST'])]
    public function configureFieldCondition(string $object, string $field, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        if (!$definition->hasField($field)) {
            throw $this->createNotFoundException(\sprintf('Object "%s" has no field "%s".', $object, $field));
        }
        $form = $this->conditionForm($definition, $definition->field($field))->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $when = $form->get('when')->getData();
            $values = array_values(array_filter(array_map(trim(...), explode(',', $this->text($form, 'values'))), static fn (string $value): bool => '' !== $value));
            $this->applyAndFlash(
                fn () => $this->manager->configureFieldCondition($definition->name, $field, \is_string($when) ? $when : null, $values),
                $this->translator->trans(\is_string($when) ? 'admin.field.condition_saved' : 'admin.field.always_applies'),
            );
        }

        return $this->redirectToRoute('admin_field_edit', ['object' => $definition->name, 'field' => $field, 'tab' => 'condition'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/objects/{object}/fields/{field}/rules', name: 'field_rules', methods: ['POST'])]
    public function changeFieldRules(string $object, string $field, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        if (!$definition->hasField($field)) {
            throw $this->createNotFoundException(\sprintf('Object "%s" has no field "%s".', $object, $field));
        }
        $form = $this->rulesForm($definition, $definition->field($field))->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // A rule the field cannot have is not in the form: left as it is.
            $rule = static fn (string $name): ?bool => $form->has($name) ? true === $form->get($name)->getData() : null;
            $this->applyAndFlash(
                fn () => $this->manager->changeFieldRules($definition->name, $field, $rule('required'), $rule('unique')),
                $this->translator->trans('admin.field.rules_saved'),
            );
        }

        return $this->redirectToRoute('admin_field_edit', ['object' => $definition->name, 'field' => $field, 'tab' => 'validation'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/objects/{object}/fields/{field}/restriction', name: 'field_restriction', methods: ['POST'])]
    public function restrictField(string $object, string $field, Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        if (!$definition->hasField($field)) {
            throw $this->createNotFoundException(\sprintf('Object "%s" has no field "%s".', $object, $field));
        }
        $form = $this->restrictionForm($definition, $definition->field($field))->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $restriction = $form->get('restriction')->getData();
            $this->applyAndFlash(
                fn () => $this->manager->restrictField($definition->name, $field, \is_string($restriction) ? FieldRestriction::tryFrom($restriction) : null),
                $this->translator->trans('admin.field.restriction_saved'),
            );
        }

        return $this->redirectToRoute('admin_field_edit', ['object' => $definition->name, 'field' => $field, 'tab' => 'access'], Response::HTTP_SEE_OTHER);
    }

    /**
     * First what the view is, then its definition: a grid's and a form's are written differently.
     */
    #[Route('/objects/{object}/views/new', name: 'view_type', methods: ['GET'])]
    public function chooseViewType(string $object): Response
    {
        $this->denyUnlessAdministrator();

        return $this->render('admin/view_type.html.twig', ['object' => $this->objectOr404($object), 'kinds' => [ViewKind::Grid, ViewKind::Form]]);
    }

    #[Route('/objects/{object}/views/new/{kind}', name: 'view_new', requirements: ['kind' => new EnumRequirement(ViewKind::class)], methods: ['GET', 'POST'])]
    public function newView(string $object, ViewKind $kind, Request $request, #[MapQueryParameter] bool $list = false): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $form = $this->viewForm($definition, $kind, null)->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $name = $this->text($form, 'name');
            if ($this->saveView($form, $definition, $kind, $name)) {
                $this->addFlash('success', $this->translator->trans('admin.view.created', ['%name%' => $name]));

                return $this->afterView($definition, $kind, $name, $request, $list);
            }
        }

        return $this->render('admin/view_edit.html.twig', ['object' => $definition, 'view' => null, 'kind' => $kind, 'form' => $form, 'list' => $list] + $this->viewEditor($definition, $kind));
    }

    #[Route('/objects/{object}/views/{kind}/{view}', name: 'view_edit', requirements: ['kind' => new EnumRequirement(ViewKind::class)], methods: ['GET', 'POST'])]
    public function editView(string $object, ViewKind $kind, string $view, Request $request, #[MapQueryParameter] bool $list = false): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $viewDefinition = $this->viewOr404($definition, $kind, $view);
        $form = $this->viewForm($definition, $kind, $viewDefinition)->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->saveView($form, $definition, $kind, $view)) {
            $this->addFlash('success', $this->translator->trans('admin.view.saved'));

            return $this->afterView($definition, $kind, $view, $request, $list);
        }

        return $this->render('admin/view_edit.html.twig', [
            'object' => $definition,
            'view' => $viewDefinition,
            'kind' => $kind,
            'form' => $form,
            'list' => $list,
            'delete_form' => $this->viewDeleteForm($definition, $viewDefinition, $list)->createView(),
        ] + $this->viewEditor($definition, $kind));
    }

    #[Route('/objects/{object}/views/{kind}/{view}/delete', name: 'view_delete', requirements: ['kind' => new EnumRequirement(ViewKind::class)], methods: ['POST'])]
    public function deleteView(string $object, ViewKind $kind, string $view, Request $request, #[MapQueryParameter] bool $list = false): Response
    {
        $this->denyUnlessAdministrator();
        $definition = $this->objectOr404($object);
        $form = $this->viewDeleteForm($definition, $this->viewOr404($definition, $kind, $view))->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->applyAndFlash(fn () => $this->manager->deleteView($definition->name, $kind, $view), $this->translator->trans('admin.view.deleted', ['%name%' => $view]));
        }

        return $this->backToViews($definition, $list);
    }

    /**
     * Where a saved view leads: to a form copying its layout, when that button saved it, else to its list.
     */
    private function afterView(ObjectDefinitionDto $object, ViewKind $kind, string $view, Request $request, bool $list): Response
    {
        if (ViewKind::Form === $kind && $request->request->getBoolean('create_form')) {
            return $this->redirectToRoute('admin_form_new', ['from' => FormProposal::fromView($object, $view)], Response::HTTP_SEE_OTHER);
        }

        return $this->backToViews($object, $list);
    }

    /**
     * The list the view was opened from: that of every object, or the object's own.
     */
    private function backToViews(ObjectDefinitionDto $object, bool $list): Response
    {
        return $list ? $this->redirectToRoute('admin_view_index', [], Response::HTTP_SEE_OTHER) : $this->backToObject($object, 'views');
    }

    /**
     * What the visual editor needs.
     *
     * @return array<string, mixed>
     */
    private function viewEditor(ObjectDefinitionDto $object, ViewKind $kind): array
    {
        return ['catalogue' => $this->editorOf($kind)->catalogue($object), 'example' => ViewKind::Grid === $kind ? self::GRID_VIEW_EXAMPLE : self::FORM_VIEW_EXAMPLE];
    }

    private function editorOf(ViewKind $kind): GridViewEditor|FormViewEditor
    {
        return match ($kind) {
            ViewKind::Grid => $this->gridEditor,
            ViewKind::Form => $this->formEditor,
        };
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function saveView(FormInterface $form, ObjectDefinitionDto $object, ViewKind $kind, string $name): bool
    {
        return $this->apply($form, fn () => $this->manager->saveView(
            $object->name,
            $kind,
            $name,
            $this->text($form, 'source'),
            true === $form->get('isDefault')->getData(),
        ));
    }

    /**
     * Runs a change; its errors become form errors (on the matching input when there is one).
     *
     * @param FormInterface<mixed> $form
     * @param callable(): mixed    $change
     */
    private function apply(FormInterface $form, callable $change): bool
    {
        try {
            $change();

            return true;
        } catch (MetadataInputInvalid $e) {
            foreach ($e->errors as $input => $messages) {
                $target = $form->has($input) ? $form->get($input) : $form;
                foreach ($messages as $message) {
                    $target->addError(new FormError($this->messageTranslator->trans($message)));
                }
            }
        } catch (InvalidFieldSettings $e) {
            $target = $form->has('settings') ? $form->get('settings') : $form;
            foreach ($e->errors as $message) {
                $target->addError(new FormError($this->messageTranslator->trans($message)));
            }
        } catch (MetadataException $e) {
            $form->addError(new FormError($this->messageTranslator->trans($e->text())));
        }

        return false;
    }

    /**
     * @param callable(): mixed $change
     */
    private function applyAndFlash(callable $change, string $success): void
    {
        try {
            $change();
            $this->addFlash('success', $success);
        } catch (MetadataException $e) {
            $this->addFlash('error', $this->messageTranslator->trans($e->text()));
        }
    }

    /**
     * @return FormInterface<mixed>
     */
    private function labelsForm(ObjectDefinitionDto $object): FormInterface
    {
        return $this->forms->createNamedBuilder('labels', FormType::class, [
            'labelSingular' => $object->labelSingular,
            'labelPlural' => $object->labelPlural,
        ], ['action' => $this->generateUrl('admin_object_labels', ['object' => $object->name])])
            ->add('labelSingular', TextType::class, ['label' => 'admin.object.singular_label'])
            ->add('labelPlural', TextType::class, ['label' => 'admin.object.plural_label'])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function labelFieldForm(ObjectDefinitionDto $object): FormInterface
    {
        $choices = [];
        foreach ($object->fields as $name => $field) {
            if ($field->storesColumn() && !$this->fieldTypes->get($field->type)->isWriteOnly()) {
                $choices[$field->label] = $name;
            }
        }

        return $this->forms->createNamedBuilder('label_field', FormType::class, ['field' => $object->labelField], [
            'action' => $this->generateUrl('admin_object_label_field', ['object' => $object->name]),
        ])
            ->add('field', ChoiceType::class, [
                'label' => 'admin.object.named_by',
                'choices' => $choices,
                'required' => false,
                'placeholder' => 'admin.object.named_by_default',
            ])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function searchForm(ObjectDefinitionDto $object): FormInterface
    {
        $fields = [];
        foreach ($object->fields as $name => $field) {
            // A relation or a many-to-many field is searched on the labels of its records.
            if (null !== $field->target()) {
                $fields[$this->translator->trans('admin.object.searched_by_label', ['%field%' => $field->label, '%object%' => mb_strtolower($this->metadata->getObject($field->target())->labelSingular)])] = $name;
            } elseif ($field->storesColumn() && !$field->isComputed() && !$this->fieldTypes->get($field->type)->isWriteOnly()) {
                $fields[$field->label] = $name;
            }
        }

        return $this->forms->createNamedBuilder('search', FormType::class, [
            'handler' => $object->searchHandler,
            'fields' => $object->searchFields ?? [],
        ], ['action' => $this->generateUrl('admin_object_search', ['object' => $object->name])])
            ->add('handler', ChoiceType::class, [
                'label' => 'admin.object.search_handler',
                'choices' => array_combine($this->searchHandlers->names(), $this->searchHandlers->names()),
                'required' => false,
                'placeholder' => 'admin.object.search_handler_default',
            ])
            ->add('fields', ChoiceType::class, [
                'label' => 'admin.object.searched_fields',
                'help' => 'admin.object.searched_fields_help',
                'choices' => $fields,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->getForm();
    }

    /**
     * The fields that may be unique together: those a single field could be unique on.
     *
     * @return FormInterface<mixed>
     */
    private function uniqueTogetherForm(ObjectDefinitionDto $object): FormInterface
    {
        $fields = [];
        foreach ($object->fields as $name => $field) {
            if ($field->storesColumn() && $this->fieldTypes->get($field->type)->supportsUnique()) {
                $fields[$field->label] = $name;
            }
        }

        return $this->forms->createNamedBuilder('unique', FormType::class, null, [
            'action' => $this->generateUrl('admin_object_unique', ['object' => $object->name]),
        ])
            ->add('fields', ChoiceType::class, [
                'label' => 'admin.fields',
                'help' => 'admin.object.unique_fields_help',
                'choices' => $fields,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->getForm();
    }

    /**
     * The name and the kind are the identity of a view: set at creation only, the kind chosen first.
     *
     * @return FormInterface<mixed>
     */
    private function viewForm(ObjectDefinitionDto $object, ViewKind $kind, ?ViewDefinitionDto $view): FormInterface
    {
        $tokens = implode(' ', array_map(static fn (string $name): string => '{'.$name.'}', array_keys($object->fields)));
        $builder = $this->forms->createNamedBuilder('view', FormType::class, [
            'name' => $view?->name,
            'source' => null === $view ? $this->editorOf($kind)->start($object) : $view->source,
            'isDefault' => $view?->isDefault,
        ]);
        if (null === $view) {
            $builder->add('name', TextType::class, ['label' => 'admin.machine_name', 'help' => 'admin.name_help']);
        }

        return $builder
            ->add('source', TextareaType::class, [
                'label' => match ($kind) {
                    ViewKind::Form => 'admin.view.layout',
                    ViewKind::Grid => 'admin.view.grid_definition',
                },
                'help' => $this->translator->trans('admin.view.fields_help', [
                    '%help%' => match ($kind) {
                        ViewKind::Form => $this->translator->trans('admin.view.form_help'),
                        ViewKind::Grid => $this->translator->trans('admin.view.grid_help'),
                    },
                    '%tokens%' => $tokens,
                ]),
                'attr' => ['rows' => 16, 'class' => 'md-code-input', 'placeholder' => ViewKind::Grid === $kind ? self::GRID_VIEW_EXAMPLE : self::FORM_VIEW_EXAMPLE, 'spellcheck' => 'false'],
            ])
            ->add('isDefault', CheckboxType::class, [
                'label' => 'admin.view.default_view',
                'required' => false,
                'help' => 'admin.view.default_help',
            ])
            ->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function viewDeleteForm(ObjectDefinitionDto $object, ViewDefinitionDto $view, bool $list = false): FormInterface
    {
        return $this->forms->createNamedBuilder('delete_view', FormType::class, null, [
            'action' => $this->generateUrl('admin_view_delete', ['object' => $object->name, 'kind' => $view->kind->value, 'view' => $view->name] + ($list ? ['list' => 1] : [])),
        ])->getForm();
    }

    /**
     * The settings of an existing field, generated from its type like those of a new field: one
     * part of them, "validation" (those deciding which values are accepted) or "settings" (the
     * others), each a form of its own on its own tab.
     *
     * @return FormInterface<mixed>
     */
    private function fieldSettingsForm(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $part): FormInterface
    {
        $builder = $this->forms->createNamedBuilder('field_'.$part, FormType::class, null, [
            'action' => $this->generateUrl('admin_field_settings', ['object' => $object->name, 'field' => $field->name] + ('validation' === $part ? ['part' => 'validation'] : [])),
        ]);
        $this->settingsForm->add($builder, $this->fieldTypes->get($field->type), $field->settings, 'validation' === $part);

        return $builder->getForm();
    }

    /**
     * The deciding fields offered: the other choice and yes/no fields of the object, each with
     * the values it can hold in the help.
     *
     * @return FormInterface<mixed>
     */
    private function conditionForm(ObjectDefinitionDto $object, FieldDefinitionDto $field): FormInterface
    {
        $choices = [];
        $help = [];
        foreach ($object->fields as $name => $candidate) {
            if ($name === $field->name || null !== $candidate->condition) {
                continue;
            }
            $widget = $this->fieldTypes->get($candidate->type)->widget($candidate->settings);
            $values = match ($widget->kind) {
                WidgetKind::Choice => array_map(strval(...), array_keys($widget->choices())),
                WidgetKind::Boolean => ['true', 'false'],
                default => null,
            };
            if (null !== $values) {
                $choices[$candidate->label] = $name;
                $help[] = \sprintf('%s: %s', $name, implode(', ', $values));
            }
        }

        return $this->forms->createNamedBuilder('condition', FormType::class, [
            'when' => $field->condition?->field,
            'values' => null === $field->condition ? '' : implode(', ', $field->condition->values),
        ], ['action' => $this->generateUrl('admin_field_condition', ['object' => $object->name, 'field' => $field->name])])
            ->add('when', ChoiceType::class, [
                'label' => 'admin.field.shown_when',
                'choices' => $choices,
                'required' => false,
                'placeholder' => 'admin.field.always',
            ])
            ->add('values', TextType::class, [
                'label' => 'admin.field.is_one_of',
                'required' => false,
                'help' => [] === $help ? 'admin.field.no_deciding_field' : $this->translator->trans('admin.field.values_help', ['%values%' => implode(' · ', $help)]),
            ])
            ->getForm();
    }

    /**
     * Whether the field is required and unique: only the rules it can have (a system field none, a
     * computed one is never required, some types are never unique).
     *
     * @return FormInterface<mixed>
     */
    private function rulesForm(ObjectDefinitionDto $object, FieldDefinitionDto $field): FormInterface
    {
        $type = $this->fieldTypes->get($field->type);
        $builder = $this->forms->createNamedBuilder('rules', FormType::class, ['required' => $field->isRequired, 'unique' => $field->isUnique], [
            'action' => $this->generateUrl('admin_field_rules', ['object' => $object->name, 'field' => $field->name]),
        ]);
        if (!$field->isSystem && !$type->isComputed()) {
            $builder->add('required', CheckboxType::class, ['label' => 'admin.field.required', 'required' => false, 'help' => 'admin.field.required_change_help']);
        }
        if (!$field->isSystem && $type->supportsUnique() && !$type->isWriteOnly() && null === $field->manyToMany()) {
            $builder->add('unique', CheckboxType::class, ['label' => 'admin.field.unique', 'required' => false, 'help' => 'admin.field.unique_change_help']);
        }

        return $builder->getForm();
    }

    /**
     * @return FormInterface<mixed>
     */
    private function restrictionForm(ObjectDefinitionDto $object, FieldDefinitionDto $field): FormInterface
    {
        return $this->forms->createNamedBuilder('restriction', FormType::class, ['restriction' => $field->restriction->value ?? ''], [
            'action' => $this->generateUrl('admin_field_restriction', ['object' => $object->name, 'field' => $field->name]),
        ])
            ->add('restriction', ChoiceType::class, [
                'label' => 'admin.field.restriction',
                'choices' => [
                    'admin.field.restriction_none' => '',
                    'admin.field.restriction_write' => FieldRestriction::Write->value,
                    'admin.field.restriction_read' => FieldRestriction::Read->value,
                ],
                'expanded' => true,
                'required' => false,
                'placeholder' => false,
            ])
            ->getForm();
    }

    /**
     * Who reads and who writes a field: whoever reads or writes its object, or the roles
     * giving its permissions; a formula or a rollup restricted by its sources says so.
     *
     * @return array{readers: string, writers: string, derived: string|null}
     */
    private function access(ObjectDefinitionDto $object, FieldDefinitionDto $field): array
    {
        $self = $object->name.'.'.$field->name;
        $derived = array_values(array_diff($field->readGuards, [$self]));
        $readers = FieldRestriction::Read === $field->restriction
            ? $this->rolesGiving(Permissions::field($object->name, $field->name, FieldAction::Read))
            : ([] === $derived ? $this->translator->trans('admin.field.whoever_reads', ['%objects%' => $object->labelPlural]) : null);
        $writers = match (true) {
            $field->isComputed() => $this->translator->trans('admin.field.nobody_writes'),
            null === $field->restriction => $this->translator->trans('admin.field.whoever_writes', ['%objects%' => $object->labelPlural]),
            default => $this->rolesGiving(Permissions::field($object->name, $field->name, FieldAction::Write)),
        };

        return [
            'readers' => $readers ?? $this->translator->trans('admin.field.derived', ['%fields%' => implode(', ', $derived)]),
            'writers' => $writers,
            'derived' => null !== $readers && [] !== $derived ? $this->translator->trans('admin.field.derived', ['%fields%' => implode(', ', $derived)]) : null,
        ];
    }

    /**
     * Whether each role of the workspace reads and writes the field, from the permissions it
     * gives, directly or through the roles it contains: the record's (read; create or update)
     * and, when the field is restricted, the field's own; reading also needs every restricted
     * field the field is computed from. Read only: a role's page changes them. A condition on
     * the records (a role's policy) may still narrow which records.
     *
     * @return list<array{role: string, reads: bool, writes: bool}>
     */
    private function roleAccess(ObjectDefinitionDto $object, FieldDefinitionDto $field): array
    {
        $rows = [];
        foreach (array_keys($this->roles->roles()) as $role) {
            $permissions = $this->effectivePermissions($role);
            $has = static fn (string $permission): bool => isset($permissions[$permission]);
            $reads = $has(Permissions::record($object->name, RecordAction::Read));
            foreach ($field->readGuards as $guard) {
                [$guardObject, $guardField] = explode('.', $guard, 2) + [1 => ''];
                $reads = $reads && $has(Permissions::field($guardObject, $guardField, FieldAction::Read));
            }
            $writes = !$field->isComputed()
                && ($has(Permissions::record($object->name, RecordAction::Create)) || $has(Permissions::record($object->name, RecordAction::Update)))
                && (null === $field->restriction || $has(Permissions::field($object->name, $field->name, FieldAction::Write)));
            $rows[] = ['role' => $role, 'reads' => $reads, 'writes' => $writes];
        }

        return $rows;
    }

    /**
     * @param array<string, true> $seen the roles walked already: a hierarchy has no circle, but a
     *                                  role reached twice is counted once
     *
     * @return array<string, true> the permissions the role gives, its child roles' included
     */
    private function effectivePermissions(string $role, array &$seen = []): array
    {
        if (isset($seen[$role])) {
            return [];
        }
        $seen[$role] = true;
        $permissions = array_fill_keys($this->roles->permissionsOf($role), true);
        foreach ($this->roles->childRolesOf($role) as $child) {
            $permissions += $this->effectivePermissions($child, $seen);
        }

        return $permissions;
    }

    private function rolesGiving(string $permission): string
    {
        $roles = array_values(array_filter(array_keys($this->roles->roles()), fn (string $role): bool => \in_array($permission, $this->roles->permissionsOf($role), true)));

        return [] === $roles
            ? $this->translator->trans('admin.field.no_role_gives')
            : $this->translator->trans('admin.field.roles_giving', ['%roles%' => implode(', ', $roles)]);
    }

    /**
     * A form with no fields, for a button that changes something (CSRF protected).
     *
     * @return FormInterface<mixed>
     */
    private function actionForm(string $name, string $route, ObjectDefinitionDto $object): FormInterface
    {
        return $this->forms->createNamedBuilder($name, FormType::class, null, [
            'action' => $this->generateUrl($route, ['object' => $object->name]),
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

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the objects.');
        }
    }

    private function objectOr404(string $name): ObjectDefinitionDto
    {
        try {
            return $this->metadata->getObject($name);
        } catch (ObjectDefinitionNotFound $e) {
            throw $this->createNotFoundException($e->getMessage(), $e);
        }
    }

    private function viewOr404(ObjectDefinitionDto $object, ViewKind $kind, string $name): ViewDefinitionDto
    {
        return $object->view($kind, $name)
            ?? throw $this->createNotFoundException(\sprintf('Object "%s" has no %s view "%s".', $object->name, $kind->value, $name));
    }

    private function fieldTypeOr404(string $name): FieldTypeInterface
    {
        try {
            return $this->fieldTypes->get($name);
        } catch (UnknownFieldType $e) {
            throw $this->createNotFoundException($e->getMessage(), $e);
        }
    }

    /**
     * One of the object's admin pages (templates/admin/object/), its sidebar marking it.
     *
     * @param 'fields'|'views'|'label_search'|'other' $page
     * @param array<string, mixed>                    $parameters the page's own
     */
    private function objectPage(ObjectDefinitionDto $object, string $page, array $parameters): Response
    {
        return $this->render(\sprintf('admin/object/%s.html.twig', $page), ['object' => $object, 'current' => $page] + $parameters);
    }

    /**
     * Back to the object's admin page the change was made on.
     *
     * @param 'fields'|'views'|'label_search'|'other' $page
     */
    private function backToObject(ObjectDefinitionDto $object, string $page): Response
    {
        return $this->redirectToRoute(self::OBJECT_PAGES[$page], ['object' => $object->name], Response::HTTP_SEE_OTHER);
    }
}
