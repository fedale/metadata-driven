<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Mcp;

use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\PeriodPreset;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * read_dashboard: what the tiles of a dashboard show the caller.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ReadDashboardTool implements McpTool
{
    public function __construct(
        private McpDashboards $mcp,
        private Dashboards $dashboards,
    ) {
    }

    public function name(): string
    {
        return 'read_dashboard';
    }

    public function title(): string
    {
        return 'Read a dashboard';
    }

    public function description(): string
    {
        return \sprintf('Gives what a dashboard shows you, with your own rights: the value of each number, the rows of each chart, table and list, as texts in your language, and the filters of the page with their value. filters chooses them, name to value: a period (%s, or two days as 2026-01-01..2026-03-31), a record\'s id, one of the choices, or an empty text for none; one left out has its default. Each tile gives its first %d rows; with tile, that one alone gives all it has. A tile not available is one you may not read.', implode(', ', array_column(PeriodPreset::cases(), 'value')), McpDashboards::ROWS);
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'dashboard' => ['type' => 'string', 'description' => 'Its name, as list_dashboards gives it.', 'maxLength' => Dashboard::MAX_NAME_LENGTH],
                'filters' => ['type' => 'object', 'description' => 'The filters to choose, name to value.'],
                'tile' => ['type' => 'integer', 'description' => 'The one tile to read, by its number.', 'minimum' => 1],
            ],
            'required' => ['dashboard'],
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
        $this->mcp->reader();
        $name = \is_string($arguments['dashboard']) ? $arguments['dashboard'] : '';
        $dashboard = $this->dashboards->open($name) ?? throw new McpToolFailed(\sprintf('No dashboard "%s" for you: list_dashboards gives those you may open.', $name));
        $tile = \is_int($arguments['tile'] ?? null) ? $arguments['tile'] : null;
        if (null !== $tile && null === $dashboard->tile($tile)) {
            throw new McpToolFailed(\sprintf('The dashboard "%s" has no tile %d: it has %d.', $name, $tile, \count($dashboard->tiles)));
        }

        return ['name' => $name] + $this->mcp->shown($dashboard, $this->mcp->choose($dashboard, \is_array($arguments['filters'] ?? null) ? $arguments['filters'] : []), $tile);
    }
}
