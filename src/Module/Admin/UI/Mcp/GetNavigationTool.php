<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * get_navigation: the home page's sections and what each opens.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class GetNavigationTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private McpNavigation $navigation,
    ) {
    }

    public function name(): string
    {
        return 'get_navigation';
    }

    public function title(): string
    {
        return 'Get the navigation';
    }

    public function description(): string
    {
        return 'Gives the navigation of the workspace, as change_navigation names it: its sections in order, by name and label, each with its items, what they open (object:<object>, form:<form>, view:<object>/<grid view>, dashboard:<dashboard>); the objects hidden (opened only through others); and those elsewhere, in no section, listed under "Other".';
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
        $this->mcp->administrator(false);

        return $this->navigation->describe();
    }
}
