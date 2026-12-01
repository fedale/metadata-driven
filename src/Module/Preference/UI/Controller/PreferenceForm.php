<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Controller;

use App\Module\Preference\Application\PreferenceSettings;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceChoicesInterface;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The form of a level's preferences, the workspace's or the system's: a select per preference (the
 * appearance, then the formats), its first choice inheriting (the system's: automatic). The same on the admin and on the console.
 */
final class PreferenceForm
{
    public function __construct(
        private readonly FormFactoryInterface $forms,
        private readonly PreferenceChoicesInterface $choices,
        private readonly PreferencesInterface $preferences,
        private readonly PreferenceSettings $settings,
    ) {
    }

    /**
     * @return FormInterface<mixed>
     */
    public function handle(PreferenceLevel $level, Request $request): FormInterface
    {
        $data = [];
        foreach (Preference::cases() as $preference) {
            $data[$preference->value] = $this->preferences->storedAt($preference, $level) ?? '';
        }
        $builder = $this->forms->createNamedBuilder('preferences', FormType::class, $data);
        foreach (Preference::cases() as $preference) {
            $builder->add($preference->value, ChoiceType::class, [
                'label' => 'preference.'.$preference->value,
                // The appearance's help says who it applies to, at each level; a format's is one.
                'help' => \in_array($preference, Preference::formats(), true) ? 'preference.'.$preference->value.'_help' : 'preference.'.$preference->value.'_help.'.$level->value,
                'choices' => $this->choices->choices($preference, $level),
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => false,
            ]);
        }
        $form = $builder->getForm()->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $values = [];
            foreach (Preference::cases() as $preference) {
                $value = $form->get($preference->value)->getData();
                $values[$preference->value] = \is_string($value) && '' !== $value ? $value : null;
            }
            $this->settings->save($level, $values);
        }

        return $form;
    }
}
