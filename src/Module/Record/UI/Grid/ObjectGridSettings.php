<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Fedale\GridviewBundle\UiSettings\UiSettingInterface;
use Fedale\GridviewBundle\UiSettings\UiSettingsResolver;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Fedale\SettingBundle\Scoped\ScopedSettingsAdmin;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The objects of the workspace with grid settings of their own, which win over the workspace's:
 * its page lists them, or a change that does nothing on one would have no explanation.
 */
final class ObjectGridSettings
{
    public function __construct(
        private readonly ScopedSettingsAdmin $stored,
        private readonly TenantProviderInterface $workspace,
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return list<array{object: ObjectDefinitionDto, settings: list<string>}> the labels of the settings each has
     */
    public function all(): array
    {
        if (!$this->stored->isSupported()) {
            return [];
        }
        $labels = [];
        foreach ($this->stored->all($this->workspace->getCurrentTenantId(), UiSettingsResolver::NAMESPACE) as $setting) {
            $definition = $this->stored->definition($setting);
            if (UiSettingsResolver::GRID_LEVEL === $setting->scope->level && $definition instanceof UiSettingInterface) {
                $labels[(string) $setting->scope->id][] = $this->translator->trans($definition->label(), [], 'GridviewBundle');
            }
        }

        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            $own = $labels[RecordGridFactory::settingsScope($object)] ?? [];
            if ([] !== $own) {
                $objects[] = ['object' => $object, 'settings' => $own];
            }
        }

        return $objects;
    }
}
