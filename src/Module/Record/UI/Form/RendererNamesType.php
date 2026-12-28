<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Form;

use App\Module\Record\UI\Grid\Setting\RenderersUiSetting;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The renderers a user may switch to, as boxes, kept as the text of a setting (RenderersUiSetting);
 * null when none is ticked.
 *
 * @extends AbstractType<mixed>
 */
final class RendererNamesType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new CallbackTransformer(
            RenderersUiSetting::parse(...),
            static fn (mixed $names): ?string => \is_array($names) && [] !== $names ? implode(',', array_filter($names, is_string(...))) : null,
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['multiple' => true, 'expanded' => true, 'choice_translation_domain' => false]);
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }
}
