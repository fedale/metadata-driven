<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

use Fedale\SettingBundle\Contract\SettingsManagerInterface;

/**
 * Whether the workspace's admin turned the assistant on (/admin/settings/assistant): off by
 * default, as it spends the tokens of the installation's model.
 */
final readonly class AssistantSwitch
{
    public const string SETTING = 'assistant.enabled';

    public function __construct(
        private SettingsManagerInterface $settings,
    ) {
    }

    public function enabled(): bool
    {
        return true === $this->settings->get(self::SETTING, false);
    }

    public function enable(bool $enabled): void
    {
        $this->settings->set(self::SETTING, $enabled, type: 'bool');
    }
}
