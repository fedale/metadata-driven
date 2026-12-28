<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use App\Module\Metadata\Contract\Dto\GridViewDto;
use Fedale\GridviewBundle\Grid\GridviewConfigRegistry;
use Fedale\GridviewBundle\UiSettings\LayoutTokenUiSetting;
use Fedale\GridviewBundle\UiSettings\UiSettingInterface;

/**
 * What a grid setting is worth when no level says: the value of the code, read from the options a
 * record grid starts from, so that a form can name it.
 */
final class GridSettingDefaults
{
    /** What the bundle does with an option left unsaid. */
    private const array UNSAID = ['pagination_mode' => 'numeric', 'filter_clear' => 'header', 'renderer' => 'table'];

    public function __construct(private readonly GridviewConfigRegistry $config)
    {
    }

    public function of(UiSettingInterface $setting): int|string|bool|null
    {
        /** @var array<string, mixed> $options */
        $options = $this->config->resolveOptions(null);
        $options['pagination'] = ['defaultPageSize' => GridViewDto::DEFAULT_PAGE_SIZE] + $this->config->resolveDataProviderPagination(null);
        $display = \is_array($options['display'] ?? null) ? $options['display'] : [];
        $display['layout'] = ['toolbar' => RecordGridFactory::TOOLBAR] + (\is_array($display['layout'] ?? null) ? $display['layout'] : []);
        $options['display'] = $display;

        if ($setting instanceof LayoutTokenUiSetting) {
            // Shown when there is something to hide.
            return $setting->apply($options, false) !== $options;
        }

        $value = $options;
        foreach (explode('.', $setting->optionPath()) as $segment) {
            $value = \is_array($value) ? ($value[$segment] ?? null) : null;
        }
        if ('filter_auto_bar' === $setting->key()) {
            return match ($value) {
                true => 'on',
                false => 'off',
                default => 'auto',
            };
        }
        if (\is_array($value)) {
            return implode(', ', array_filter($value, is_scalar(...)));
        }

        return \is_int($value) || \is_string($value) || \is_bool($value) ? $value : (self::UNSAID[$setting->key()] ?? null);
    }
}
