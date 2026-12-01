<?php

declare(strict_types=1);

namespace App\Module\Preference\Application;

use App\Module\Preference\Contract\BrandingInterface;
use App\Shared\Message\Message;
use App\Shared\Workspace\Workspaces;
use Fedale\SettingBundle\Contract\SettingsAdminInterface;
use Fedale\SettingBundle\Contract\SettingsManagerInterface;
use Fedale\SettingBundle\Contract\StoredSetting;
use Fedale\SettingBundle\Exception\SettingValidationException;
use Fedale\SettingBundle\Manager\SettingsManager;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\ScopedSettingsAdmin;
use Fedale\SettingBundle\Scoped\ScopedSettingsWriter;
use Fedale\SettingBundle\Scoped\SettingDefinitionInterface;
use Fedale\SettingBundle\Scoped\StoredScopedSetting;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every setting stored by fedale/setting-bundle, of every tenant (the system's, 0, and each
 * workspace's number), for the system console (docs/settings.md, "Every stored setting"): the
 * free-form ones (core.setting) and the scoped ones (core.setting_scoped). Through the bundle's
 * administration services, so that its cache follows every change.
 *
 * The branding's values are read-only here: their files are kept apart, by WorkspaceBranding.
 */
final class SettingsAdministration
{
    /** The types of a free-form setting, as the bundle stores them. */
    public const array TYPES = ['string', 'int', 'float', 'bool', 'json'];

    /**
     * @param iterable<SettingDefinitionInterface> $definitions
     */
    public function __construct(
        private readonly SettingsManagerInterface $settings,
        private readonly SettingsAdminInterface $free,
        private readonly ScopedSettingsAdmin $scoped,
        private readonly ScopedSettingsWriter $writer,
        private readonly Workspaces $workspaces,
        #[AutowireIterator('fedale_setting.definition')]
        private readonly iterable $definitions,
    ) {
    }

    /**
     * The tenants a setting may belong to: the system, then each workspace by its number.
     *
     * @return array<int, string> tenant id => the workspace's name, '' for the system
     */
    public function tenants(): array
    {
        $tenants = [SettingsManager::GLOBAL_TENANT => ''];
        foreach ($this->workspaces->all() as $workspace) {
            $tenants[$workspace->number] = $workspace->name;
        }

        return $tenants;
    }

    /**
     * @return list<StoredSetting>
     */
    public function freeSettings(?int $tenantId = null): array
    {
        return $this->free->isSupported() ? $this->free->all($tenantId) : [];
    }

    public function freeSetting(int $tenantId, string $key): ?StoredSetting
    {
        return $this->free->isSupported() ? $this->free->find($key, $tenantId) : null;
    }

    /**
     * Writes a free-form setting from what was typed: the value read as its type.
     *
     * @throws InvalidSetting a value that is not of its type, or that the bundle's rules refuse
     */
    public function saveFree(int $tenantId, string $key, string $type, string $value, bool $active): void
    {
        $key = trim($key);
        if ('' === $key || \strlen($key) > 255) {
            throw new InvalidSetting(new Message('setting.key_invalid', 'A key has 1 to 255 characters.'));
        }
        try {
            $this->settings->set($key, self::read($type, $value), $tenantId, $type);
        } catch (SettingValidationException $e) {
            throw new InvalidSetting(new Message('setting.refused', 'Refused: %reasons%', ['reasons' => implode(' ', $e->getViolationMessages())]), $e);
        }
        if (!$active) {
            $this->free->setActive($key, false, $tenantId);
        }
    }

    public function setFreeActive(int $tenantId, string $key, bool $active): bool
    {
        return $this->free->setActive($key, $active, $tenantId);
    }

    public function deleteFree(int $tenantId, string $key): bool
    {
        return $this->free->delete($key, $tenantId);
    }

    /** A free-form setting's value, as a form shows it and takes it back. */
    public static function write(mixed $value): string
    {
        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            \is_array($value) => (string) json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            \is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * @return list<StoredScopedSetting>
     */
    public function scopedSettings(?int $tenantId = null, ?string $namespace = null): array
    {
        return $this->scoped->isSupported() ? $this->scoped->all($tenantId, '' === $namespace ? null : $namespace) : [];
    }

    public function scopedSetting(int $tenantId, string $namespace, Scope $scope, string $key): ?StoredScopedSetting
    {
        foreach ($this->scopedSettings($tenantId, $namespace) as $setting) {
            if ($setting->scope->equals($scope) && $setting->key === $key) {
                return $setting;
            }
        }

        return null;
    }

    /** The definition of a stored value; null: an orphan (its setting is gone), to delete. */
    public function definitionOf(StoredScopedSetting $setting): ?SettingDefinitionInterface
    {
        return $this->scoped->definition($setting);
    }

    /**
     * The declared scoped settings, "namespace key" => definition, by namespace and key.
     *
     * @return array<string, SettingDefinitionInterface>
     */
    public function definitions(): array
    {
        $definitions = [];
        foreach ($this->definitions as $definition) {
            $definitions[$definition->namespace().' '.$definition->key()] = $definition;
        }
        ksort($definitions);

        return $definitions;
    }

    /**
     * The namespaces with values stored or settings declared.
     *
     * @return list<string>
     */
    public function namespaces(): array
    {
        $namespaces = array_map(static fn (SettingDefinitionInterface $definition): string => $definition->namespace(), $this->definitions());
        foreach ($this->scopedSettings() as $setting) {
            $namespaces[] = $setting->namespace;
        }
        $namespaces = array_values(array_unique($namespaces));
        sort($namespaces);

        return $namespaces;
    }

    /** Whether a namespace's values are someone else's to change (the branding's, with its files). */
    public function isManagedElsewhere(string $namespace): bool
    {
        return BrandingInterface::NAMESPACE === $namespace;
    }

    /**
     * Sets a scoped setting, checked by the bundle (declared, settable at that scope, of its type,
     * one of its choices, its constraints).
     *
     * @throws InvalidSetting
     */
    public function saveScoped(int $tenantId, string $namespace, Scope $scope, string $key, string $value): void
    {
        $this->assertChangeable($namespace);
        if ('' === $value) {
            throw new InvalidSetting(new Message('setting.value_empty', 'A value is needed: delete the setting to clear it.'));
        }
        try {
            $this->writer->save($namespace, $scope, [$key => $value], $tenantId);
        } catch (SettingValidationException $e) {
            throw new InvalidSetting(new Message('setting.refused', 'Refused: %reasons%', ['reasons' => implode(' ', $e->getViolationMessages())]), $e);
        }
    }

    /**
     * Removes a scoped value, its definition gone or not: its scope inherits again.
     *
     * @throws InvalidSetting
     */
    public function deleteScoped(int $tenantId, string $namespace, Scope $scope, string $key): void
    {
        $this->assertChangeable($namespace);
        $this->scoped->remove($namespace, $scope, $key, $tenantId);
    }

    /**
     * A scope as it prints itself: "global", or "<level>:<id>" ("grid:users").
     *
     * @throws InvalidSetting a level or an id a scope cannot have
     */
    public static function scope(string $scope): Scope
    {
        $parts = explode(':', trim($scope), 2);
        $level = $parts[0];
        $id = $parts[1] ?? null;
        if (Scope::GLOBAL_LEVEL === $level || '' === $level) {
            return Scope::global();
        }
        try {
            return new Scope($level, null === $id || '' === $id ? null : $id);
        } catch (\InvalidArgumentException) {
            throw new InvalidSetting(new Message('setting.scope_invalid', '"%scope%" is no scope: global, or a level and an id, such as grid:users.', ['scope' => $scope]));
        }
    }

    private function assertChangeable(string $namespace): void
    {
        if ($this->isManagedElsewhere($namespace)) {
            throw new InvalidSetting(new Message('setting.managed_elsewhere', 'The settings of %namespace% are changed on their own page.', ['namespace' => $namespace]));
        }
    }

    /**
     * A typed value from text: an integer, a number, true or false, JSON.
     *
     * @throws InvalidSetting
     */
    private static function read(string $type, string $value): mixed
    {
        $invalid = static fn (): InvalidSetting => new InvalidSetting(new Message('setting.value_not_of_type', 'This value is no %type%.', ['type' => $type]));

        return match ($type) {
            'string' => $value,
            'int' => false !== ($int = filter_var(trim($value), \FILTER_VALIDATE_INT)) ? $int : throw $invalid(),
            'float' => is_numeric(trim($value)) ? (float) trim($value) : throw $invalid(),
            'bool' => match (strtolower(trim($value))) {
                'true', '1', 'yes', 'on' => true,
                'false', '0', 'no', 'off' => false,
                default => throw $invalid(),
            },
            'json' => (static function () use ($value, $invalid): mixed {
                try {
                    return json_decode($value, true, 64, \JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw $invalid();
                }
            })(),
            default => throw new InvalidSetting(new Message('setting.type_unknown', 'Unknown type "%type%": string, int, float, bool or json.', ['type' => $type])),
        };
    }
}
