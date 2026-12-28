<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use App\Module\Record\UI\Grid\Setting\RenderersUiSetting;
use Fedale\GridviewBundle\UiSettings\UiSettingsResolver;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\ScopeChain;
use Fedale\SettingBundle\Scoped\ScopedSettingsResolver;

/**
 * Which renderers a record grid maps, hence offers to switch to, and which one it opens with, from
 * all those it could have (RecordGridFactory::options()): the settings choose, and the one it opens
 * with is always among them. Without a setting: the table, and the board of a view that has one.
 */
final class RecordGridRenderers
{
    public function __construct(private readonly ScopedSettingsResolver $settings)
    {
    }

    /**
     * @param array<string, mixed> $options the grid's, with every renderer mapped
     * @param string|null          $scope   of the settings; null to read none
     * @param array<string, mixed> $pinned  the settings the view says itself
     *
     * @return array<string, mixed>
     */
    public function choose(array $options, ?string $scope, array $pinned): array
    {
        $display = \is_array($options['display'] ?? null) ? $options['display'] : [];
        $renderer = \is_array($display['renderer'] ?? null) ? $display['renderer'] : [];
        /** @var array<string, mixed> $map */
        $map = \is_array($renderer['map'] ?? null) ? $renderer['map'] : [];

        $default = null;
        $offered = RenderersUiSetting::STANDARD;
        if (null !== $scope) {
            $chain = new ScopeChain([new Scope(UiSettingsResolver::GRID_LEVEL, $scope), Scope::global()]);
            $default = $this->settings->get(UiSettingsResolver::NAMESPACE, 'renderer', $chain, $options)?->value;
            $chosen = RenderersUiSetting::parse($this->settings->get(UiSettingsResolver::NAMESPACE, RenderersUiSetting::KEY, $chain, $options)?->value);
            $offered = [] === $chosen ? $offered : $chosen;
        }
        $chosen = RenderersUiSetting::parse($pinned[RenderersUiSetting::KEY] ?? null);
        $offered = [] === $chosen ? $offered : $chosen;
        $opens = $pinned['renderer'] ?? null;
        $default = \is_string($opens) && isset($map[$opens]) ? $opens : $default;
        $default = \is_string($default) && isset($map[$default]) ? $default : 'table';

        $map = array_intersect_key($map, array_flip([...$offered, $default]));
        $display['renderer'] = ['default' => $default, 'map' => $map];
        if ('table' !== $default && 1 === \count($map)) {
            // Without a table to switch to, the bundle adds neither: no headers to sort or filter from.
            $layout = \is_array($display['layout'] ?? null) ? $display['layout'] : [];
            $toolbar = \is_string($layout['toolbar'] ?? null) ? $layout['toolbar'] : RecordGridFactory::TOOLBAR;
            $display['layout'] = ['toolbar' => $toolbar.' {sortBar} {filterBar}'] + $layout;
        }
        $options['display'] = $display;

        return $options;
    }
}
