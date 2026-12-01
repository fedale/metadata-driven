<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Definition;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferencesInterface;
use Fedale\SettingBundle\Scoped\AbstractSettingDefinition;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\SettingType;

/**
 * The colour theme of a workspace (its tenant) or of the system (tenant 0).
 */
final class ThemeSetting extends AbstractSettingDefinition
{
    /** The themes a level may force, besides auto. */
    public const array THEMES = ['light', 'dark'];

    public function namespace(): string
    {
        return PreferencesInterface::NAMESPACE;
    }

    public function key(): string
    {
        return Preference::Theme->value;
    }

    public function type(): SettingType
    {
        return SettingType::Enum;
    }

    public function label(): string
    {
        return 'preference.theme';
    }

    public function supportsScope(Scope $scope): bool
    {
        return $scope->isGlobal();
    }

    public function choices(?Scope $scope): array
    {
        return ['preference.theme.light' => 'light', 'preference.theme.dark' => 'dark', 'preference.auto' => PreferencesInterface::AUTO];
    }
}
