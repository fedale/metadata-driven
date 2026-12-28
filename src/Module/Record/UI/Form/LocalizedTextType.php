<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Form;

use App\Module\Record\UI\Grid\Setting\LocalizedTextUiSetting;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Intl\Locales;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;

/**
 * A text per language of the application, as the JSON a setting keeps (LocalizedTextUiSetting);
 * null when every one is empty.
 *
 * @extends AbstractType<mixed>
 */
final class LocalizedTextType extends AbstractType
{
    /**
     * @param list<string> $locales
     */
    public function __construct(#[Autowire('%kernel.enabled_locales%')] private readonly array $locales)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach ($this->locales as $locale) {
            $builder->add($locale, TextType::class, [
                'label' => mb_ucfirst(Locales::getName($locale)),
                'required' => false,
                'attr' => ['maxlength' => LocalizedTextUiSetting::MAX_LENGTH, 'lang' => $locale],
                'constraints' => [new Length(max: LocalizedTextUiSetting::MAX_LENGTH)],
            ]);
        }
        $builder->addModelTransformer(new CallbackTransformer(
            LocalizedTextUiSetting::parse(...),
            static function (mixed $texts): ?string {
                $texts = array_filter(\is_array($texts) ? $texts : [], static fn (mixed $text): bool => \is_string($text) && '' !== trim($text));

                return [] === $texts ? null : json_encode($texts, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['compound' => true, 'translation_domain' => false, 'required' => false, 'error_bubbling' => false]);
    }
}
