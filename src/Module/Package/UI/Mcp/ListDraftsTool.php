<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Domain\Draft\PackageDraft;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_drafts: the caller's drafts.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListDraftsTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'list_drafts';
    }

    public function title(): string
    {
        return 'List drafts';
    }

    public function description(): string
    {
        return 'Lists your drafts of packages (each named as its package, vendor/name), with their files and when they last changed. A draft stays until you delete it, installed or not.';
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
        return ['drafts' => array_map(static fn (PackageDraft $draft): array => [
            'name' => $draft->name,
            'files' => array_keys($draft->files),
            'bytes' => $draft->size(),
            'updatedAt' => $draft->updatedAt->format(\DATE_ATOM),
        ], $this->drafts->owned($this->mcp->owner(false)))];
    }
}
