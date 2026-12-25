<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Mcp;

use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * delete_dashboard: a dashboard deleted. The records it showed stay.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class DeleteDashboardTool implements McpTool
{
    public function __construct(
        private McpDashboards $mcp,
        private DashboardAdministration $administration,
    ) {
    }

    public function name(): string
    {
        return 'delete_dashboard';
    }

    public function title(): string
    {
        return 'Delete a dashboard';
    }

    public function description(): string
    {
        return 'Deletes a dashboard, with the translations of its texts and its place in the navigation; the records it showed stay. Cannot be undone: keep its definition (get_dashboard) first if it may come back.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'dashboard' => ['type' => 'string', 'description' => 'Its name.', 'maxLength' => Dashboard::MAX_NAME_LENGTH],
            ],
            'required' => ['dashboard'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $name = \is_string($arguments['dashboard']) ? $arguments['dashboard'] : '';
        if (null === $this->administration->find($name)) {
            throw new McpToolFailed(\sprintf('No dashboard "%s": list_dashboards gives them.', $name));
        }
        $this->administration->delete($name);

        return ['deleted' => $name];
    }
}
