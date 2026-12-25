<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Mcp;

use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * save_dashboard: a dashboard made, or its definition replaced.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class SaveDashboardTool implements McpTool
{
    public function __construct(
        private McpDashboards $mcp,
        private DashboardAdministration $administration,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function name(): string
    {
        return 'save_dashboard';
    }

    public function title(): string
    {
        return 'Save a dashboard';
    }

    public function description(): string
    {
        return 'Makes a dashboard, or replaces the definition of the one of that name: its YAML definition, as get_dashboard gives it and describe_platform explains (dashboards), objects, fields and roles by name. Everything wrong is told at once and nothing is saved. Without roles every member sees it, each with their own rights on the records. It opens at /d/<name>; change_navigation puts it in a section (dashboard:<name>).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'dashboard' => ['type' => 'string', 'description' => 'Its name, snake_case.', 'maxLength' => Dashboard::MAX_NAME_LENGTH],
                'definition' => ['type' => 'string', 'description' => 'Its YAML definition.', 'maxLength' => 262144],
            ],
            'required' => ['dashboard', 'definition'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // The definition it replaces is gone.
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $name = \is_string($arguments['dashboard']) ? $arguments['dashboard'] : '';
        $definition = \is_string($arguments['definition']) ? $arguments['definition'] : '';
        $dashboard = $this->administration->find($name);
        $this->mcp->checked(function () use ($name, $definition, $dashboard): void {
            null === $dashboard ? $this->administration->create($name, $definition) : $this->administration->update($dashboard, $definition);
        });

        return ['name' => $name, 'made' => null === $dashboard, 'address' => $this->urls->generate('dashboard_show', ['name' => $name])];
    }
}
