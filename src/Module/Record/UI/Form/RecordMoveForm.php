<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Form;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Application\Move\RecordMover;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Dto\TransitionOption;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * What a move asks before it is made: which transition to take, when more than one leads to the
 * lane, and the fields the record needs there. It carries the names of the fields it asks, so
 * that the answer is read with the same controls.
 */
final class RecordMoveForm
{
    private const string NAME = 'move';

    public function __construct(
        private readonly FormFactoryInterface $formFactory,
        private readonly RecordFormFactory $records,
        private readonly RecordMover $mover,
    ) {
    }

    /**
     * @param list<TransitionOption> $transitions
     * @param list<string>           $fields
     *
     * @return FormInterface<mixed>
     */
    public function create(ObjectDefinitionDto $object, RecordOutput $record, array $transitions, array $fields): FormInterface
    {
        // The token is the move's: the board sends it along with the form.
        $builder = $this->formFactory->createNamedBuilder(self::NAME, FormType::class, options: ['csrf_protection' => false]);
        $builder->add('asked', HiddenType::class, ['data' => implode(',', $fields)]);
        if (\count($transitions) > 1) {
            $choices = [];
            foreach ($transitions as $option) {
                $choices[$option->name] = $option->label;
            }
            $builder->add('transition', ChoiceType::class, [
                'label' => 'record.move.transition',
                // By name: two transitions may have the same label.
                'choices' => array_keys($choices),
                'choice_label' => static fn (string $name): string => $choices[$name],
                'choice_translation_domain' => false,
                'expanded' => true,
                'constraints' => [new NotBlank()],
            ]);
        }
        $current = $this->records->data($object, $record);
        $group = $builder->create('values', FormType::class, ['label' => false, 'data' => array_intersect_key($current, array_flip($fields))]);
        $this->records->addControls($group, $object, $fields, false, $current);

        return $builder->add($group)->getForm();
    }

    /**
     * The fields the submitted form asked for, null when none was submitted. Only those a move
     * may ask: the names come back from the browser.
     *
     * @return list<string>|null
     */
    public function asked(ObjectDefinitionDto $object, Request $request): ?array
    {
        $names = $request->request->all()[self::NAME]['asked'] ?? null;
        if (!\is_string($names)) {
            return null;
        }

        return array_values(array_filter(
            array_unique(explode(',', $names)),
            fn (string $name): bool => $object->hasField($name) && $this->mover->canFillIn($object, $object->field($name)),
        ));
    }

    /**
     * @param FormInterface<mixed> $form
     *
     * @return array<string, mixed>
     */
    public function values(FormInterface $form): array
    {
        $values = [];
        foreach ($form->get('values')->all() as $name => $child) {
            if (!$child->isDisabled()) {
                $values[(string) $name] = $child->getData();
            }
        }

        return $values;
    }

    /**
     * @param FormInterface<mixed> $form
     */
    public function transition(FormInterface $form): ?string
    {
        $transition = $form->has('transition') ? $form->get('transition')->getData() : null;

        return \is_string($transition) ? $transition : null;
    }

    /**
     * @param FormInterface<mixed> $form
     */
    public function addErrors(FormInterface $form, RecordValidationFailed $failure): void
    {
        $this->records->addErrors($form->get('values'), $failure);
    }
}
