<?php

declare(strict_types=1);

namespace App\Module\Rule\UI\Form;

use App\Module\Rule\Contract\InvalidRule;
use App\Module\Rule\Contract\Rule;
use App\Module\Rule\Contract\RuleDescriberInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\RuleProblem;
use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\Contract\RuleValidatorInterface;
use App\Module\Rule\UI\RuleEditorSchema;
use App\Shared\Message\MessageTranslator;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A rule as a form field, for any form that needs one:
 *
 *     $builder->add('visible_when', RuleType::class, ['schema' => $schema]);
 *
 * Its data is a Rule, or null for none. The field is a textarea of the rule's JSON, which
 * rule_builder_controller.js replaces with the visual editor (rows of field, operator and value
 * in all / any groups), writing the JSON back on every change: without JavaScript the JSON is
 * still edited by hand. The rule is checked against the schema on submit, and each problem keeps
 * the path of its condition, for the editor to show it on that row.
 *
 * @extends AbstractType<Rule|null>
 */
final class RuleType extends AbstractType
{
    public function __construct(
        private readonly RuleValidatorInterface $validator,
        private readonly RuleDescriberInterface $describer,
        private readonly MessageTranslator $messages,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var RuleSchema $schema */
        $schema = $options['schema'];
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?Rule $rule): string => null === $rule ? '' : json_encode(RuleJson::encode($rule), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            function (?string $json): ?Rule {
                if (null === $json || '' === trim($json)) {
                    return null;
                }
                try {
                    return RuleJson::decodeString($json);
                } catch (InvalidRule $e) {
                    $failure = new TransformationFailedException($e->getMessage(), 0, $e);
                    // Shown as it is: the translator finds no such key in the validators domain.
                    $failure->setInvalidMessage($this->messages->trans($e->problems[0]->message));

                    throw $failure;
                }
            },
        ));
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($schema): void {
            // The event holds the view data (the JSON): the rule is the form's.
            $rule = $event->getForm()->getData();
            if (!$rule instanceof Rule) {
                return;
            }
            foreach ($this->validator->problems($rule, $schema) as $problem) {
                $event->getForm()->addError(new FormError($this->messages->trans($problem->message), null, [], null, $problem));
            }
        });
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        /** @var RuleSchema $schema */
        $schema = $options['schema'];
        $translate = fn (string $key): string => $this->translator->trans($key);
        $problems = [];
        foreach ($form->getErrors() as $error) {
            $cause = $error->getCause();
            $problems[] = ['path' => $cause instanceof RuleProblem ? $cause->path : '', 'message' => $error->getMessage()];
        }
        $rule = $form->getData();

        $view->vars['rule_problems'] = $problems;
        $view->vars['rule_description'] = $rule instanceof Rule && [] === $problems ? $this->describer->describe($rule, $schema) : null;
        $view->vars['rule_describe_url'] = $this->urls->generate('rule_describe');
        $view->vars['rule_editor'] = [
            ...RuleEditorSchema::encode($schema, $translate),
            ...RuleEditorSchema::operators($translate),
            'maxDepth' => RuleValidatorInterface::MAX_DEPTH,
            'texts' => $this->texts(),
        ];
        $attr = \is_array($view->vars['attr']) ? $view->vars['attr'] : [];
        $view->vars['attr'] = ['rows' => 8, ...$attr, 'spellcheck' => 'false'];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setRequired('schema')
            ->setAllowedTypes('schema', RuleSchema::class)
            ->setDefaults([
                'required' => false,
                // The problems are the field's own, for the editor to place on their rows.
                'error_bubbling' => false,
                'invalid_message' => 'The rule is not valid.',
            ]);
    }

    public function getParent(): string
    {
        return TextareaType::class;
    }

    public function getBlockPrefix(): string
    {
        return 'rule';
    }

    /**
     * The editor's texts, in the user's language.
     *
     * @return array<string, string>
     */
    private function texts(): array
    {
        $keys = [
            'all', 'any', 'connector', 'switch', 'add_condition', 'add_group', 'remove_condition', 'remove_group',
            'subject', 'fields', 'variables', 'unknown', 'operator', 'value', 'low', 'high', 'list_hint',
            'use_variable', 'use_value', 'empty', 'empty_group', 'invalid_json',
        ];
        $texts = [];
        foreach ($keys as $key) {
            $texts[$key] = $this->translator->trans('rule.editor.'.$key);
        }

        return [
            ...$texts,
            'and' => $this->translator->trans('rule.describe.and'),
            'or' => $this->translator->trans('rule.describe.or'),
            'yes' => $this->translator->trans('rule.describe.yes'),
            'no' => $this->translator->trans('rule.describe.no'),
        ];
    }
}
