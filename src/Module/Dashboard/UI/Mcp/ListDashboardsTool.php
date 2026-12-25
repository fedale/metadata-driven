<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Mcp;

use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Application\SharedDashboards;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_dashboards: the dashboards the caller may open.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListDashboardsTool implements McpTool
{
    public function __construct(
        private McpDashboards $mcp,
        private Dashboards $dashboards,
        private PersonalDashboards $personal,
        private SharedDashboards $shared,
    ) {
    }

    public function name(): string
    {
        return 'list_dashboards';
    }

    public function title(): string
    {
        return 'List the dashboards';
    }

    public function description(): string
    {
        return 'Lists the dashboards you may open: pages of numbers, charts and lists on the records, made by an administrator, by you for yourself (personal: true, its name an id) or by a colleague who shared it with you (shared_by). Look here first when someone asks how things are going: read_dashboard gives what one shows.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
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
        $dashboards = [];
        foreach ($this->dashboards->sections() as $section) {
            foreach ($section->dashboards as $name => $dashboard) {
                $dashboards[] = [
                    'name' => $name,
                    'title' => $dashboard->label,
                    'description' => $dashboard->description,
                    'section' => $section->label,
                    'tiles' => array_map(static fn (TileDefinition $tile): string => $tile->label, $dashboard->tiles),
                ];
            }
        }

        foreach ($this->personal->all() as $id => $dashboard) {
            $dashboards[] = [
                'name' => $id,
                'title' => $dashboard->label,
                'description' => $dashboard->description,
                'section' => null,
                'personal' => true,
                'tiles' => array_map(static fn (TileDefinition $tile): string => $tile->label, $dashboard->tiles),
            ];
        }

        $owners = $this->shared->owners();
        foreach ($this->shared->all() as $id => $dashboard) {
            $dashboards[] = [
                'name' => $id,
                'title' => $dashboard->label,
                'description' => $dashboard->description,
                'section' => null,
                'shared_by' => $owners[$id] ?? null,
                'tiles' => array_map(static fn (TileDefinition $tile): string => $tile->label, $dashboard->tiles),
            ];
        }

        return ['dashboards' => $dashboards];
    }
}
