<?php

declare(strict_types=1);

namespace App\Module\Preference\Application;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Fedale\SettingBundle\Exception\SettingValidationException;
use Fedale\SettingBundle\Manager\SettingsManager;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\ScopedSettingsWriter;

/**
 * Saves the preferences of the current workspace or of the system, through fedale/setting-bundle's
 * single write choke point (types and choices checked there). The account's are the User module's.
 */
final class PreferenceSettings
{
    public function __construct(
        private readonly ScopedSettingsWriter $writer,
        private readonly TenantProviderInterface $tenants,
        private readonly PreferencesInterface $preferences,
    ) {
    }

    /**
     * @param array<string, string|null> $values preference => value; null or "" inherits again
     *
     * @throws SettingValidationException an unknown preference or value; nothing is saved then
     * @throws \LogicException            the workspace's level, with no workspace
     */
    public function save(PreferenceLevel $level, array $values): void
    {
        foreach (array_keys($values) as $key) {
            null !== Preference::tryFrom($key) || throw new SettingValidationException($key, ['Unknown preference.']);
        }
        $tenant = match ($level) {
            PreferenceLevel::Workspace => $this->preferences->hasWorkspace() ? $this->tenants->getCurrentTenantId() : throw new \LogicException('No workspace to save its preferences for.'),
            PreferenceLevel::System => SettingsManager::GLOBAL_TENANT,
            PreferenceLevel::Account, PreferenceLevel::Automatic => throw new \LogicException(\sprintf('The %s level is not saved here.', $level->value)),
        };
        $this->writer->save(PreferencesInterface::NAMESPACE, Scope::global(), $values, $tenant);
    }
}
