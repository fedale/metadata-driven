<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * describe_platform: how a model is built here (PlatformGuide).
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class DescribePlatformTool implements McpTool
{
    public function __construct(
        private PlatformGuide $guide,
    ) {
    }

    public function name(): string
    {
        return 'describe_platform';
    }

    public function title(): string
    {
        return 'Describe the platform';
    }

    public function description(): string
    {
        return 'Explains how to build an application on metadata-driven (its objects, fields, relations, statuses, seeds, roles, navigation, views, forms, dashboards and workflows), as a package: the format, every field type and its settings, how a view, a form, a dashboard and a workflow are written, the JSON Schema of each kind of document, a complete example package (a small CRM), and the names the workspace already uses. Read it before write_draft; the design_app prompt gives the questions to ask the person first.';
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
        return $this->guide->describe();
    }
}
