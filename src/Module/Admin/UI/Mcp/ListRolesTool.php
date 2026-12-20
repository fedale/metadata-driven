<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_roles: the roles of the workspace and what each gives.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListRolesTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private McpRoles $describer,
        private WorkspaceRolesInterface $roles,
    ) {
    }

    public function name(): string
    {
        return 'list_roles';
    }

    public function title(): string
    {
        return 'List the roles';
    }

    public function description(): string
    {
        return 'Lists the roles of the workspace: for each, its record permissions by object (read, create, update, delete, share), those holding only on records matching conditions, its other permissions, the roles it includes, and whether you may change it (save_role): not a role giving more than you hold, nor one held by someone who does.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false];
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
        $this->mcp->roleManager(false);

        return ['roles' => array_map($this->describer->describe(...), array_keys($this->roles->roles()))];
    }
}
