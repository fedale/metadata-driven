<?php

declare(strict_types=1);

namespace App\Module\Preference\Application;

use App\Module\Preference\Application\Definition\ThemeSetting;
use App\Module\Preference\Contract\Dto\ResolvedPreference;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Fedale\SettingBundle\Manager\SettingsManager;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\ScopedSettingsResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The workspace's and the system's values are fedale/setting-bundle's scoped settings, at the global
 * scope of the workspace's tenant and of tenant 0. They are read one level at a time (values()),
 * not along the bundle's chain, to know which level a value comes from.
 */
final class Preferences implements PreferencesInterface
{
    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        private readonly ScopedSettingsResolver $settings,
        private readonly TenantProviderInterface $tenants,
        #[Autowire('%kernel.enabled_locales%')]
        private readonly array $enabledLocales,
    ) {
    }

    public function resolve(Preference $preference, ?string $account): ResolvedPreference
    {
        if (null !== $account && $this->isChoice($preference, $account)) {
            return new ResolvedPreference($account, PreferenceLevel::Account);
        }

        return $this->inheritedBy($preference, PreferenceLevel::Account);
    }

    public function values(Preference $preference): array
    {
        return match ($preference) {
            Preference::Theme => ThemeSetting::THEMES,
            Preference::Locale => $this->enabledLocales,
        };
    }

    public function storedAt(Preference $preference, PreferenceLevel $level): ?string
    {
        $tenant = match ($level) {
            PreferenceLevel::Workspace => $this->hasWorkspace() ? $this->tenants->getCurrentTenantId() : null,
            PreferenceLevel::System => SettingsManager::GLOBAL_TENANT,
            PreferenceLevel::Account, PreferenceLevel::Automatic => null,
        };
        if (null === $tenant) {
            return null;
        }
        $value = $this->settings->values(self::NAMESPACE, Scope::global(), $tenant)[$preference->value] ?? null;

        return \is_string($value) && $this->isChoice($preference, $value) ? $value : null;
    }

    public function inheritedBy(Preference $preference, PreferenceLevel $level): ResolvedPreference
    {
        $above = match ($level) {
            PreferenceLevel::Account => [PreferenceLevel::Workspace, PreferenceLevel::System],
            PreferenceLevel::Workspace => [PreferenceLevel::System],
            PreferenceLevel::System, PreferenceLevel::Automatic => [],
        };
        foreach ($above as $candidate) {
            $value = $this->storedAt($preference, $candidate);
            if (null !== $value) {
                return new ResolvedPreference($value, $candidate);
            }
        }

        return new ResolvedPreference(self::AUTO, PreferenceLevel::Automatic);
    }

    public function hasWorkspace(): bool
    {
        return SettingsManager::GLOBAL_TENANT !== $this->tenants->getCurrentTenantId();
    }

    private function isChoice(Preference $preference, string $value): bool
    {
        return self::AUTO === $value || \in_array($value, $this->values($preference), true);
    }
}
