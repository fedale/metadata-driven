<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\PackageDrafts;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * delete_draft: a draft deleted; what it installed stays.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class DeleteDraftTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'delete_draft';
    }

    public function title(): string
    {
        return 'Delete a draft';
    }

    public function description(): string
    {
        return 'Deletes one of your drafts and its files. What an install of it made in the workspace stays.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['draft' => ['type' => 'string', 'description' => 'The draft\'s name, vendor/name.', 'maxLength' => 100]],
            'required' => ['draft'],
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
        $name = \is_string($arguments['draft'] ?? null) ? $arguments['draft'] : '';
        if (!$this->drafts->delete($this->mcp->owner(true), $name)) {
            throw new McpToolFailed(\sprintf('You have no draft "%s".', $name));
        }

        return ['deleted' => $name];
    }
}
