<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Controller;

use App\Module\Preference\Application\InvalidSetting;
use App\Module\Preference\Application\SettingsAdministration;
use App\Shared\Message\Message;
use App\Shared\Message\MessageTranslator;
use App\Shared\SystemLog\SecretValue;
use App\Shared\SystemLog\SystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use Fedale\SettingBundle\Scoped\Scope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every setting stored by fedale/setting-bundle, on the console (its system admins, security.yaml):
 * the free-form ones and the scoped ones, of the system and of every workspace; created, changed,
 * deactivated, deleted (docs/settings.md, "Every stored setting").
 */
#[Route('/console/settings/stored', name: 'console_settings_stored')]
final class ConsoleSettingsAdminController extends AbstractController
{
    public function __construct(
        private readonly SettingsAdministration $settings,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly SystemAdminLog $log,
    ) {
    }

    /**
     * The list, a tab per kind (free, scoped), filtered by tenant and, for the scoped ones, by
     * namespace.
     */
    #[Route('', name: '', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $tab = 'scoped' === $request->query->getString('tab') ? 'scoped' : 'free';
        $tenant = '' === $request->query->getString('tenant') ? null : $request->query->getInt('tenant');
        $namespace = $request->query->getString('namespace');
        $scoped = 'scoped' === $tab ? $this->settings->scopedSettings($tenant, $namespace) : [];

        return $this->render('console/settings_stored.html.twig', [
            'tab' => $tab,
            'tenant' => $tenant,
            'namespace' => $namespace,
            'tenants' => $this->settings->tenants(),
            'namespaces' => $this->settings->namespaces(),
            'free' => 'free' === $tab ? $this->settings->freeSettings($tenant) : [],
            'scoped' => array_map(fn ($setting): array => [
                'setting' => $setting,
                'orphan' => null === $this->settings->definitionOf($setting),
                'managed' => $this->settings->isManagedElsewhere($setting->namespace),
            ], $scoped),
        ]);
    }

    #[Route('/free', name: '_free', methods: ['GET', 'POST'])]
    public function free(Request $request, MessageTranslator $messages): Response
    {
        $tenant = $request->query->has('tenant') ? $request->query->getInt('tenant') : null;
        $key = $request->query->getString('key');
        $existing = null === $tenant || '' === $key ? null : $this->settings->freeSetting($tenant, $key);
        if (null !== $tenant && '' !== $key && null === $existing) {
            throw $this->createNotFoundException('No such setting.');
        }

        $form = $this->forms->createNamedBuilder('setting', FormType::class, null === $existing ? ['type' => 'string', 'active' => true] : [
            'tenant' => $existing->tenantId,
            'key' => $existing->name,
            'type' => $existing->type,
            'value' => SettingsAdministration::write($existing->value),
            'active' => $existing->active,
        ])
            ->add('tenant', ChoiceType::class, ['label' => 'setting.tenant', 'choices' => $this->tenantChoices(), 'choice_translation_domain' => false, 'disabled' => null !== $existing])
            ->add('key', TextType::class, ['label' => 'setting.key', 'disabled' => null !== $existing])
            ->add('type', ChoiceType::class, ['label' => 'setting.type', 'help' => 'setting.type_help', 'choices' => array_combine(SettingsAdministration::TYPES, SettingsAdministration::TYPES), 'choice_translation_domain' => false])
            ->add('value', TextareaType::class, ['label' => 'setting.value', 'required' => false, 'empty_data' => '', 'attr' => ['rows' => 3, 'class' => 'md-code']])
            ->add('active', CheckboxType::class, ['label' => 'setting.active', 'help' => 'setting.active_help', 'required' => false])
            ->getForm()
            ->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $tenant = $existing->tenantId ?? self::tenant($form);
                $key = $existing->name ?? self::text($form, 'key');
                $this->settings->saveFree($tenant, $key, self::text($form, 'type'), self::text($form, 'value'), true === $form->get('active')->getData());
                $this->log->record('setting.saved', subject: ['tenant' => $tenant, 'key' => $key], details: [
                    'old' => null === $existing ? null : SecretValue::shown($key, SettingsAdministration::write($existing->value)),
                    'new' => SecretValue::shown($key, self::text($form, 'value')),
                    'active' => true === $form->get('active')->getData(),
                ]);
                $this->addFlash('success', $this->translator->trans('setting.saved'));

                return $this->redirectToRoute('console_settings_stored', ['tab' => 'free'], Response::HTTP_SEE_OTHER);
            } catch (InvalidSetting $e) {
                $form->get('value')->addError(new FormError($messages->trans($e->text)));
            }
        }

        return $this->render('console/setting_form.html.twig', [
            'form' => $form->createView(),
            'tab' => 'free',
            'editing' => null !== $existing,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/free/active', name: '_free_active', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function freeActive(Request $request): Response
    {
        $payload = $request->getPayload();
        if (!$this->settings->setFreeActive($payload->getInt('tenant'), $payload->getString('key'), $payload->getBoolean('active'))) {
            throw $this->createNotFoundException('No such setting.');
        }
        $this->log->record($payload->getBoolean('active') ? 'setting.activated' : 'setting.deactivated', subject: ['tenant' => $payload->getInt('tenant'), 'key' => $payload->getString('key')]);
        $this->addFlash('success', $this->translator->trans('setting.saved'));

        return $this->redirectToRoute('console_settings_stored', ['tab' => 'free'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/free/delete', name: '_free_delete', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function freeDelete(Request $request): Response
    {
        $payload = $request->getPayload();
        $existing = $this->settings->freeSetting($payload->getInt('tenant'), $payload->getString('key'));
        if (!$this->settings->deleteFree($payload->getInt('tenant'), $payload->getString('key'))) {
            throw $this->createNotFoundException('No such setting.');
        }
        $this->log->record('setting.deleted', subject: ['tenant' => $payload->getInt('tenant'), 'key' => $payload->getString('key')], details: [
            'old' => null === $existing ? null : SecretValue::shown($payload->getString('key'), SettingsAdministration::write($existing->value)),
        ]);
        $this->addFlash('success', $this->translator->trans('setting.deleted'));

        return $this->redirectToRoute('console_settings_stored', ['tab' => 'free'], Response::HTTP_SEE_OTHER);
    }

    /**
     * A scoped setting: a new one picks a declared setting and a scope; an existing one changes
     * its value only.
     */
    #[Route('/scoped', name: '_scoped', methods: ['GET', 'POST'])]
    public function scoped(Request $request, MessageTranslator $messages): Response
    {
        $query = $request->query;
        $existing = null;
        if ($query->has('tenant')) {
            try {
                $scope = SettingsAdministration::scope($query->getString('scope'));
            } catch (InvalidSetting) {
                throw $this->createNotFoundException('No such setting.');
            }
            $existing = $this->settings->scopedSetting($query->getInt('tenant'), $query->getString('namespace'), $scope, $query->getString('key'))
                ?? throw $this->createNotFoundException('No such setting.');
            if (null === $this->settings->definitionOf($existing) || $this->settings->isManagedElsewhere($existing->namespace)) {
                throw $this->createNotFoundException('This setting cannot be changed here.');
            }
        }
        $definitions = $this->settings->definitions();
        $settingChoices = [];
        foreach ($definitions as $id => $definition) {
            if (!$this->settings->isManagedElsewhere($definition->namespace())) {
                $settingChoices[$definition->namespace().' · '.$definition->key()] = $id;
            }
        }

        $form = $this->forms->createNamedBuilder('setting', FormType::class, null === $existing ? ['scope' => Scope::GLOBAL_LEVEL] : [
            'tenant' => $existing->tenantId,
            'setting' => $existing->namespace.' '.$existing->key,
            'scope' => (string) $existing->scope,
            'value' => $existing->value,
        ])
            ->add('tenant', ChoiceType::class, ['label' => 'setting.tenant', 'choices' => $this->tenantChoices(), 'choice_translation_domain' => false, 'disabled' => null !== $existing])
            ->add('setting', ChoiceType::class, ['label' => 'setting.setting', 'choices' => $settingChoices, 'choice_translation_domain' => false, 'disabled' => null !== $existing])
            ->add('scope', TextType::class, ['label' => 'setting.scope', 'help' => 'setting.scope_help', 'disabled' => null !== $existing])
            ->add('value', TextType::class, ['label' => 'setting.value', 'help' => 'setting.scoped_value_help', 'required' => false, 'empty_data' => ''])
            ->getForm()
            ->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $definition = $definitions[null === $existing ? self::text($form, 'setting') : $existing->namespace.' '.$existing->key] ?? null;
            try {
                if (null === $definition) {
                    throw new InvalidSetting(new Message('setting.unknown', 'No such setting is declared.'));
                }
                $tenant = $existing->tenantId ?? self::tenant($form);
                $scope = $existing->scope ?? SettingsAdministration::scope(self::text($form, 'scope'));
                $this->settings->saveScoped($tenant, $definition->namespace(), $scope, $definition->key(), self::text($form, 'value'));
                $this->log->record('setting.scoped_saved', subject: ['tenant' => $tenant, 'namespace' => $definition->namespace(), 'key' => $definition->key(), 'scope' => (string) $scope], details: [
                    'old' => null === $existing ? null : SecretValue::shown([$definition->namespace(), $definition->key()], SettingsAdministration::write($existing->value)),
                    'new' => SecretValue::shown([$definition->namespace(), $definition->key()], self::text($form, 'value')),
                ]);
                $this->addFlash('success', $this->translator->trans('setting.saved'));

                return $this->redirectToRoute('console_settings_stored', ['tab' => 'scoped'], Response::HTTP_SEE_OTHER);
            } catch (InvalidSetting $e) {
                $form->get('value')->addError(new FormError($messages->trans($e->text)));
            }
        }

        return $this->render('console/setting_form.html.twig', [
            'form' => $form->createView(),
            'tab' => 'scoped',
            'editing' => null !== $existing,
            // The choices of each declared setting, as a hint under the value.
            'choices' => array_map(static fn ($definition): ?array => $definition->choices(null), $definitions),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/scoped/delete', name: '_scoped_delete', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function scopedDelete(Request $request, MessageTranslator $messages): Response
    {
        $payload = $request->getPayload();
        $subject = ['tenant' => $payload->getInt('tenant'), 'namespace' => $payload->getString('namespace'), 'key' => $payload->getString('key'), 'scope' => $payload->getString('scope')];
        try {
            $scope = SettingsAdministration::scope($payload->getString('scope'));
            $existing = $this->settings->scopedSetting($payload->getInt('tenant'), $payload->getString('namespace'), $scope, $payload->getString('key'));
            $this->settings->deleteScoped($payload->getInt('tenant'), $payload->getString('namespace'), $scope, $payload->getString('key'));
            $this->log->record('setting.scoped_deleted', subject: $subject, details: [
                'old' => null === $existing ? null : SecretValue::shown([$payload->getString('namespace'), $payload->getString('key')], SettingsAdministration::write($existing->value)),
            ]);
            $this->addFlash('success', $this->translator->trans('setting.deleted'));
        } catch (InvalidSetting $e) {
            $this->log->record('setting.scoped_deleted', subject: $subject, outcome: SystemAdminOutcome::Refused, details: ['reason' => $e->text->key]);
            $this->addFlash('error', $messages->trans($e->text));
        }

        return $this->redirectToRoute('console_settings_stored', ['tab' => 'scoped'], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return array<string, int> label => tenant id
     */
    private function tenantChoices(): array
    {
        $choices = [];
        foreach ($this->settings->tenants() as $id => $name) {
            $choices['' === $name ? $this->translator->trans('setting.system') : \sprintf('%s (%d)', $name, $id)] = $id;
        }

        return $choices;
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function tenant(FormInterface $form): int
    {
        $tenant = $form->get('tenant')->getData();

        return \is_int($tenant) ? $tenant : throw new \LogicException('The form gave no tenant.');
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $child): string
    {
        $value = $form->get($child)->getData();

        return \is_string($value) ? $value : '';
    }
}
