<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Mcp;

use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Application\DashboardProposal;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * get_dashboard: a dashboard's definition to change with save_dashboard, or a first one proposed.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class GetDashboardTool implements McpTool
{
    public function __construct(
        private McpDashboards $mcp,
        private DashboardAdministration $administration,
        private DashboardProposal $proposal,
        private MetadataRegistryInterface $metadata,
    ) {
    }

    public function name(): string
    {
        return 'get_dashboard';
    }

    public function title(): string
    {
        return 'Get a dashboard\'s definition';
    }

    public function description(): string
    {
        return 'Gives the YAML definition of a dashboard, which save_dashboard takes back; or, with from instead (object:deal, form:order), a first dashboard proposed for that object or form, from the types of its fields, with a free name: change it as the person wants, see it with preview_dashboard, then save it. For whoever administers the model; read_dashboard gives what one shows.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'dashboard' => ['type' => 'string', 'description' => 'Its name; leave it out with from.', 'maxLength' => Dashboard::MAX_NAME_LENGTH],
                'from' => ['type' => 'string', 'description' => 'What to propose one for: object:<object> or form:<form>.', 'maxLength' => 70],
            ],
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
        $name = $arguments['dashboard'] ?? null;
        $from = $arguments['from'] ?? null;
        if (\is_string($name) === \is_string($from)) {
            throw new McpToolFailed('Say which dashboard, or what to propose one from: one of the two.');
        }
        if (\is_string($name)) {
            $dashboard = $this->administration->find($name) ?? throw new McpToolFailed(\sprintf('No dashboard "%s": list_dashboards gives them.', $name));

            return ['name' => $name, 'saved' => true, 'definition' => $dashboard->source];
        }
        [$kind, $of] = [...explode(':', (string) $from, 2), ''];
        $definition = match (true) {
            'object' === $kind && $this->metadata->hasObject($of) => $this->proposal->ofObject($of),
            'form' === $kind && $this->metadata->hasForm($of) => $this->proposal->ofForm($of),
            default => throw new McpToolFailed(\sprintf('Nothing "%s" to propose a dashboard from: write object:<object> (list_objects) or form:<form> (get_form).', $from)),
        };

        return ['name' => $this->administration->freeName($of), 'saved' => false, 'definition' => $definition];
    }
}
