<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\UI\Form\LocalizedTextType;
use App\Module\Record\UI\Form\RendererNamesType;
use App\Module\Record\UI\Grid\Setting\LocalizedTextUiSetting;
use App\Module\Record\UI\Grid\Setting\RenderersUiSetting;
use Fedale\GridviewBundle\UiSettings\GridDescriptor;
use Fedale\GridviewBundle\UiSettings\UiSettingInterface;
use Fedale\GridviewBundle\UiSettings\UiSettingsFormBuilder;
use Fedale\GridviewBundle\UiSettings\UiSettingsResolver;
use Fedale\SettingBundle\Exception\SettingValidationException;
use Fedale\SettingBundle\Manager\SettingsManager;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\ScopeChain;
use Fedale\SettingBundle\Scoped\ScopedSettingsResolver;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The form of the grids' settings, the same at every level (docs/settings.md, "The grids"): an
 * object's, in the window above its grids; the workspace's (/admin/settings/grids); the system's
 * (/console/settings/grids), where there is no workspace. An empty field inherits, and names what
 * it gets and from where.
 */
final class GridSettingsForm
{
    public const string NAME = 'gv_ui_settings';

    /** The settings by group, in the order of the pages; one left out comes at the end. */
    public const array GROUPS = [
        'rows' => ['page_size', 'page_sizes', 'pagination_mode', 'page_select', 'page_select_from'],
        'appearance' => ['renderer', 'renderers', 'show_thead', 'responsive', 'reorder_columns', 'empty_text', 'caption'],
        'filters' => ['filters_in_header', 'filter_auto_bar', 'filter_inline_clear', 'filter_clear', 'filter_choices_from', 'use_turbo', 'max_query_length'],
        'toolbar' => ['show_title', 'show_search', 'show_saved_searches', 'show_columns_menu', 'show_export', 'show_summary', 'show_page_size'],
    ];

    public function __construct(
        private readonly UiSettingsFormBuilder $forms,
        private readonly UiSettingsResolver $settings,
        private readonly ScopedSettingsResolver $stored,
        private readonly RecordGridDescriptors $descriptors,
        private readonly GridSettingDefaults $defaults,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Saves a valid form; a value the settings refuse leaves its error on its field, and the form
     * invalid.
     *
     * @param ObjectDefinitionDto|null $object null for the workspace's level, or the system's where
     *                                         there is no workspace
     *
     * @return FormInterface<mixed>
     */
    public function handle(Request $request, string $action, ?ObjectDefinitionDto $object = null): FormInterface
    {
        $grid = null === $object ? null : $this->descriptors->describe($object);
        $scope = $grid->id ?? UiSettingsResolver::GLOBAL_SCOPE;
        $settings = $this->settings->settingsFor($grid);
        $form = $this->forms->build(self::NAME, $action, $settings, array_intersect_key($this->settings->values($scope), $settings), [], $grid);
        $this->ownFields($form, $settings, $grid);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $values = $form->getData();
            try {
                $this->settings->save($scope, array_intersect_key(\is_array($values) ? $values : [], $settings), $grid);
            } catch (SettingValidationException $e) {
                $field = $form->has($e->getKey()) ? $form->get($e->getKey()) : $form;
                foreach ($e->getViolationMessages() as $message) {
                    $field->addError(new FormError($message));
                }
            }
        }

        return $form;
    }

    /**
     * The form to draw, each empty field naming what it inherits.
     *
     * @param FormInterface<mixed> $form
     */
    public function view(FormInterface $form, ?ObjectDefinitionDto $object = null): FormView
    {
        $grid = null === $object ? null : $this->descriptors->describe($object);
        $own = null === $grid ? Scope::global() : new Scope(UiSettingsResolver::GRID_LEVEL, $grid->id);
        $chain = new ScopeChain($own->isGlobal() ? [$own] : [$own, Scope::global()]);
        $inherited = $this->stored->inherited(UiSettingsResolver::NAMESPACE, $chain, $grid?->options);

        $view = $form->createView();
        foreach ($this->settings->settingsFor($grid) as $key => $setting) {
            $resolved = $inherited[$key] ?? null;
            $value = null === $resolved ? $this->defaults->of($setting) : $resolved->value;
            $from = match (true) {
                null === $resolved => 'automatic',
                SettingsManager::GLOBAL_TENANT === $resolved->tenantId => 'system',
                default => 'workspace',
            };
            $inherits = fn (string $text): string => $this->translator->trans('preference.inherit.'.$from, ['%value%' => $text]);
            $field = $view->children[$key];
            if ($setting instanceof LocalizedTextUiSetting) {
                foreach ($field->children as $locale => $child) {
                    $text = null === $resolved ? (null === $value ? '' : $this->translator->trans((string) $value, [], 'GridviewBundle', (string) $locale)) : $setting->text($value, (string) $locale);
                    $child->vars['attr'] = ('' === (string) $text ? [] : ['placeholder' => $inherits((string) $text)]) + (\is_array($child->vars['attr']) ? $child->vars['attr'] : []);
                }
                continue;
            }
            if ($setting instanceof RenderersUiSetting) {
                // Boxes have no placeholder: with none ticked, what applies is in the help.
                $names = null === $resolved ? RenderersUiSetting::STANDARD : RenderersUiSetting::parse($value);
                $field->vars['help'] = (\is_string($field->vars['help']) ? $field->vars['help'] : '').' '.$this->translator->trans('record.grid_settings.none_ticked', ['%inherited%' => $inherits(implode(', ', array_map($this->renderer(...), $names)))]);
                continue;
            }
            $placeholder = $inherits($this->text($setting, $grid, $value));
            if (\array_key_exists('placeholder', $field->vars)) {
                $field->vars['placeholder'] = $placeholder;
            } else {
                $field->vars['attr'] = ['placeholder' => $placeholder] + (\is_array($field->vars['attr']) ? $field->vars['attr'] : []);
            }
        }

        return $view;
    }

    /**
     * What a saved form changed, each with its old and its new value (null: it inherits).
     *
     * @param FormInterface<mixed> $form
     *
     * @return array<string, array{old: int|string|bool|null, new: int|string|bool|null}>
     */
    public static function changes(FormInterface $form): array
    {
        $before = $form->getConfig()->getData();
        $changes = [];
        foreach ($form as $key => $field) {
            $old = self::scalar(\is_array($before) ? ($before[$key] ?? null) : null);
            $new = self::scalar($field->getData());
            if ($old !== $new) {
                $changes[(string) $key] = ['old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }

    /**
     * The settings the bundle's form would ask as one text: several choices, a text per language.
     *
     * @param FormInterface<mixed>              $form
     * @param array<string, UiSettingInterface> $settings
     */
    private function ownFields(FormInterface $form, array $settings, ?GridDescriptor $grid): void
    {
        foreach ($settings as $key => $setting) {
            $options = [
                'label' => $this->translator->trans($setting->label(), [], 'GridviewBundle'),
                'help' => implode(' ', array_filter([
                    null === $setting->help() ? null : $this->translator->trans($setting->help(), [], 'GridviewBundle'),
                    // The views that set it themselves, as the bundle's form tells on the others.
                    $grid->hints[$key] ?? null,
                ])),
                'translation_domain' => false,
                'required' => false,
            ];
            if ($setting instanceof LocalizedTextUiSetting) {
                $form->add($key, LocalizedTextType::class, $options);
            } elseif ($setting instanceof RenderersUiSetting) {
                $form->add($key, RendererNamesType::class, $options + ['choices' => array_combine(array_map($this->renderer(...), RenderersUiSetting::ALL), RenderersUiSetting::ALL)]);
            }
        }
    }

    private function renderer(string $name): string
    {
        return $this->translator->trans('ui_settings.renderer.'.$name, [], 'GridviewBundle');
    }

    /** A value as its field writes it: the label of its choice, or itself. */
    private function text(UiSettingInterface $setting, ?GridDescriptor $grid, mixed $value): string
    {
        $label = array_search($value, $setting->choicesFor($grid), true);

        return false === $label ? (\is_scalar($value) ? (string) $value : '') : $this->translator->trans((string) $label, [], 'GridviewBundle');
    }

    private static function scalar(mixed $value): int|string|bool|null
    {
        return \is_int($value) || \is_bool($value) || (\is_string($value) && '' !== $value) ? $value : null;
    }
}
