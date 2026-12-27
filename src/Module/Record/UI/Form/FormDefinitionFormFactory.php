<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Form;

use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormNodeDto;
use App\Module\Metadata\Contract\Dto\FormNodeMode;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Contract\Dto\FormNodeInput;
use App\Module\Record\Contract\Dto\FormRecord;
use App\Module\Record\Contract\Exception\FormValidationFailed;
use App\Shared\Message\MessageTranslator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Builds the form of a form definition, and converts between its data and the
 * records: FormRecord → form data → FormNodeInput.
 *
 * The data of a node: ['id' => ?string, 'values' => [...], 'service' => [...],
 * 'sections' => [name => node data, or a list of row node data]].
 */
final class FormDefinitionFormFactory
{
    public function __construct(
        private readonly FormFactoryInterface $formFactory,
        private readonly MessageTranslator $messages,
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly RecordFormFactory $forms,
        private readonly FieldAccess $fieldAccess,
    ) {
    }

    /**
     * @return FormInterface<array<string, mixed>>
     */
    public function create(FormDefinitionDto $form, ?FormRecord $record, bool $readOnly = false, bool $csrf = true): FormInterface
    {
        return $this->formFactory->createNamed('form', FormNodeType::class, $this->data($form->root, $record), [
            'node' => $form->root,
            'label' => false,
            'disabled' => $readOnly,
            'csrf_protection' => $csrf,
        ]);
    }

    /**
     * The form of a definition being written: nothing to fill in nor to submit, and a row in every
     * one-to-many section, which would show nothing without one.
     *
     * @return FormInterface<array<string, mixed>>
     */
    public function preview(FormDefinitionDto $form): FormInterface
    {
        return $this->formFactory->createNamed('form', FormNodeType::class, $this->data($form->root, null, 1), [
            'node' => $form->root,
            'label' => false,
            'disabled' => true,
            'csrf_protection' => false,
        ]);
    }

    /**
     * The data of a node: the record's values, or the default values for a new one; a new
     * one-to-many section starts with its minimum number of rows, or with $rows when that is more.
     *
     * @return array<string, mixed>
     */
    public function data(FormNodeDto $node, ?FormRecord $record, int $rows = 0): array
    {
        $sections = [];
        foreach ($node->sections as $section) {
            $current = $record?->sections[$section->name] ?? null;
            if (FormNodeMode::One === $section->mode) {
                $sections[$section->name] = $this->data($section, $current instanceof FormRecord ? $current : null, $rows);
                continue;
            }
            $list = array_map(fn (FormRecord $row): array => $this->data($section, $row, $rows), \is_array($current) ? $current : []);
            while (\count($list) < max($section->min, $rows)) {
                $list[] = $this->data($section, null, $rows);
            }
            $sections[$section->name] = $list;
        }

        // Only the fields the node shows: the "via" field is the form's business.
        $object = $this->metadata->getObject($node->object);
        $values = array_intersect_key($this->forms->data($object, $record?->record), array_flip($node->fieldNames($object)));

        return [
            'id' => $record?->record->id,
            'values' => $values,
            'service' => [],
            'sections' => $sections,
        ];
    }

    /**
     * The submitted data of a node as the input of the form record manager.
     */
    public function input(FormNodeDto $node, mixed $data): FormNodeInput
    {
        $data = \is_array($data) ? $data : [];
        $sections = [];
        foreach ($node->sections as $section) {
            $sectionData = \is_array($data['sections'] ?? null) ? ($data['sections'][$section->name] ?? null) : null;
            if (FormNodeMode::One === $section->mode) {
                $sections[$section->name] = $this->input($section, $sectionData);
                continue;
            }
            $rows = [];
            foreach (\is_array($sectionData) ? $sectionData : [] as $key => $row) {
                $rows[$key] = $this->input($section, $row);
            }
            $sections[$section->name] = $rows;
        }
        $id = $data['id'] ?? null;
        /** @var array<string, mixed> $values keyed by field name, as the form builds them */
        $values = \is_array($data['values'] ?? null) ? $data['values'] : [];
        // The rows of a junction object the user may only read are shown, not input.
        $object = $this->metadata->getObject($node->object);
        // Neither are the fields the user may not write (their controls are disabled, a new
        // record's data still holds their defaults), nor those they may not read (no control).
        $values = array_filter(
            $values,
            fn (string $name): bool => !$object->hasField($name)
                || ($this->fieldAccess->canWrite($object, $object->field($name), null === $id || '' === $id) && (null === $object->field($name)->manyToMany()?->through || $this->forms->editsRows($object->field($name)))),
            \ARRAY_FILTER_USE_KEY,
        );
        /** @var array<string, mixed> $service keyed by service field name */
        $service = \is_array($data['service'] ?? null) ? $data['service'] : [];

        return new FormNodeInput(\is_string($id) && '' !== $id ? $id : null, $values, $service, $sections);
    }

    /**
     * Puts each error on the input its path names ("sections.profile.values.city"), or on the
     * nearest form that exists along that path.
     *
     * @template T
     *
     * @param FormInterface<T> $form
     */
    public function addErrors(FormInterface $form, FormValidationFailed $failure): void
    {
        foreach ($failure->errors as $path => $messages) {
            $target = RecordFormFactory::errorTarget($form, $path);
            foreach ($messages as $message) {
                $target->addError(new FormError($this->messages->trans($message)));
            }
        }
    }
}
