<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Mcp;

use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * preview_dashboard: what a definition would show, or what is wrong with it; nothing is saved.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class PreviewDashboardTool implements McpTool
{
    public function __construct(
        private McpDashboards $mcp,
        private DashboardAdministration $administration,
    ) {
    }

    public function name(): string
    {
        return 'preview_dashboard';
    }

    public function title(): string
    {
        return 'Preview a dashboard';
    }

    public function description(): string
    {
        return 'Checks a dashboard\'s YAML definition and gives what it would show you, tile by tile, as read_dashboard does, without saving it; or everything wrong with it, each by its place (tiles.2.sort is the sort of the second tile). Do it before save_dashboard, and tell the person what the dashboard would hold.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'definition' => ['type' => 'string', 'description' => 'Its YAML definition.', 'maxLength' => 262144],
            ],
            'required' => ['definition'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(false);
        $definition = $this->mcp->checked(fn (): DashboardDefinition => $this->administration->verified(\is_string($arguments['definition']) ? $arguments['definition'] : ''));

        return $this->mcp->shown($definition, $this->mcp->choose($definition, []));
    }
}
