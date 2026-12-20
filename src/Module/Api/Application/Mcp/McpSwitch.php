<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Mcp;

use Fedale\SettingBundle\Contract\SettingsManagerInterface;

/**
 * The workspace's MCP server, on or off (docs/mcp.md): off until an admin turns it on.
 */
final readonly class McpSwitch
{
    public const string SETTING = 'api.mcp_enabled';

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
