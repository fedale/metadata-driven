<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use App\Module\Metadata\Contract\Dto\GridOption;
use App\Module\Metadata\Contract\GridOptionCatalogInterface;
use App\Module\Record\UI\Grid\Setting\LocalizedTextUiSetting;
use App\Module\Record\UI\Grid\Setting\RenderersUiSetting;
use App\Shared\Message\Message;
use Fedale\GridviewBundle\UiSettings\IntUiSetting;
use Fedale\GridviewBundle\UiSettings\PageSizesUiSetting;
use Fedale\GridviewBundle\UiSettings\UiSettingInterface;
use Fedale\GridviewBundle\UiSettings\UiSettingsResolver;
use Fedale\SettingBundle\Scoped\SettingDefinitionRegistry;
use Fedale\SettingBundle\Scoped\SettingType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Intl\Locales;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The settings of the grids as the options of a view, and the catalog the Metadata module checks
 * grid views against. In a view a list is a list and the texts are a map, where a setting is
 * stored as one text.
 */
final class GridOptions implements GridOptionCatalogInterface
{
    /** A key of the view itself. */
    private const string PAGE_SIZE = 'page_size';

    /**
     * @param list<string> $locales
     */
    public function __construct(
        private readonly SettingDefinitionRegistry $definitions,
        private readonly ValidatorInterface $validator,
        private readonly TranslatorInterface $translator,
        #[Autowire('%kernel.enabled_locales%')]
        private readonly array $locales,
        #[Autowire('%kernel.default_locale%')]
        private readonly string $defaultLocale,
    ) {
    }

    /**
     * What a view gives, without a setting the application no longer offers: the grid would refuse it.
     *
     * @param array<string, int|string|bool> $values
     *
     * @return array<string, int|string|bool>
     */
    public function offered(array $values): array
    {
        return array_intersect_key($values, $this->settings() + [self::PAGE_SIZE => true]);
    }

    public function names(): array
    {
        return array_keys($this->settings());
    }

    public function options(): array
    {
        $options = [];
        foreach ($this->settings() as $name => $setting) {
            [$kind, $choices] = match (true) {
                $setting instanceof LocalizedTextUiSetting => ['texts', array_map(static fn (string $locale): array => ['value' => $locale, 'label' => mb_ucfirst(Locales::getName($locale))], $this->locales)],
                $setting instanceof RenderersUiSetting => ['names', $this->renderers()],
                $setting instanceof PageSizesUiSetting => ['numbers', []],
                $setting instanceof IntUiSetting => ['integer', []],
                self::RENDERER === $name => ['choice', $this->renderers()],
                default => ['choice', $this->choices($setting)],
            };
            $options[] = new GridOption(
                $name,
                $this->group($name),
                $this->text($setting->label()),
                null === $setting->help() ? null : $this->text($setting->help()),
                $kind,
                $choices,
                $setting instanceof IntUiSetting ? $setting->min : null,
                match (true) {
                    $setting instanceof IntUiSetting => $setting->max,
                    $setting instanceof LocalizedTextUiSetting => LocalizedTextUiSetting::MAX_LENGTH,
                    default => null,
                },
            );
        }

        return $options;
    }

    public function errors(string $name, mixed $value): array
    {
        $setting = $this->settings()[$name];
        if ($setting instanceof IntUiSetting) {
            return $setting->isApplicable($value, null) ? [] : [new Message('metadata.grid_view.grid_option_integer', 'must be an integer from %min% to %max%.', ['min' => $setting->min, 'max' => $setting->max])];
        }
        if (SettingType::Bool === $setting->type()) {
            return \is_bool($value) ? [] : [new Message('metadata.grid_view.grid_option_flag', 'must be true or false.')];
        }
        $choices = array_column(self::RENDERER === $name ? $this->renderers() : $this->choices($setting), 'value');
        if ([] !== $choices) {
            return \in_array($value, $choices, true) ? [] : [new Message('metadata.grid_view.grid_option_choice', 'must be one of %choices%.', ['choices' => implode(', ', $choices)])];
        }
        // The messages of the validator are in the user's language already.
        $errors = [];
        foreach ($this->validator->validate($this->normalize($setting, $value), $setting->constraints()) as $violation) {
            $errors[] = (string) $violation->getMessage();
        }

        return $errors;
    }

    public function compile(string $name, mixed $value): int|string|bool
    {
        $compiled = $this->normalize($this->settings()[$name], $value);

        return \is_int($compiled) || \is_bool($compiled) || \is_string($compiled) ? $compiled : throw new \InvalidArgumentException(\sprintf('The value of the grid option "%s" is not valid.', $name));
    }

    /** As the setting is stored; a value of another shape stays as it is, for the checks to refuse. */
    private function normalize(UiSettingInterface $setting, mixed $value): mixed
    {
        if ($setting instanceof LocalizedTextUiSetting) {
            $texts = \is_string($value) ? [$this->defaultLocale => $value] : $value;

            return \is_array($texts) ? json_encode($texts, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) : null;
        }
        if ($setting instanceof PageSizesUiSetting || $setting instanceof RenderersUiSetting) {
            if (!\is_array($value) || !array_is_list($value)) {
                return null;
            }
            $texts = [];
            foreach ($value as $one) {
                if ((!\is_int($one) && !\is_string($one)) || \is_int($one) !== $setting instanceof PageSizesUiSetting) {
                    return null;
                }
                $texts[] = (string) $one;
            }

            return implode(', ', $texts);
        }

        return $value;
    }

    /**
     * @return array<string, UiSettingInterface> in the order of their form
     */
    private function settings(): array
    {
        $settings = array_filter(
            $this->definitions->all(UiSettingsResolver::NAMESPACE),
            static fn (object $setting): bool => $setting instanceof UiSettingInterface && self::PAGE_SIZE !== $setting->key(),
        );
        $ordered = [];
        foreach (array_merge(...array_values(GridSettingsForm::GROUPS)) as $name) {
            if (isset($settings[$name])) {
                $ordered[$name] = $settings[$name];
            }
        }

        return $ordered + $settings;
    }

    private function group(string $name): string
    {
        return array_find_key(GridSettingsForm::GROUPS, static fn (array $names): bool => \in_array($name, $names, true)) ?? array_key_last(GridSettingsForm::GROUPS);
    }

    /**
     * @return list<array{value: int|string|bool, label: string}>
     */
    private function choices(UiSettingInterface $setting): array
    {
        $choices = [];
        foreach ($setting->choicesFor(null) as $label => $value) {
            if (!\is_float($value)) {
                $choices[] = ['value' => $value, 'label' => $this->text((string) $label)];
            }
        }

        return $choices;
    }

    /**
     * The board too, which no setting of every grid offers.
     *
     * @return list<array{value: string, label: string}>
     */
    private function renderers(): array
    {
        return array_map(fn (string $name): array => ['value' => $name, 'label' => $this->text('ui_settings.renderer.'.$name)], RenderersUiSetting::ALL);
    }

    private function text(string $key): string
    {
        return $this->translator->trans($key, [], 'GridviewBundle');
    }
}
