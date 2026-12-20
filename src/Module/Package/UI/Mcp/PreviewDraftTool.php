<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Shared\Mcp\McpTool;
use Fedale\PackageFormat\InvalidPackage;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * preview_draft: the install, rolled back, as metadata:package:install --dry-run.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class PreviewDraftTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'preview_draft';
    }

    public function title(): string
    {
        return 'Preview a draft\'s install';
    }

    public function description(): string
    {
        return 'Goes through the whole install of a draft in this workspace, then rolls it back: nothing changes. Gives what it would make (objects, fields, views, forms, records, roles, navigation sections), or every reason the workspace refuses it (a name it already has, a rule of the application). Show the person what it would make, and install_draft once they agree.';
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
        // Rolled back: the workspace is as it was.
        return true;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $draft = $this->mcp->draft($this->mcp->owner(true), $arguments['draft'] ?? null);
        try {
            return ['installable' => true, 'would_make' => McpDrafts::report($this->drafts->preview($draft)), 'problems' => []];
        } catch (InvalidPackage $e) {
            return ['installable' => false, 'would_make' => null, 'problems' => array_map(strval(...), $e->problems)];
        } catch (InstallRefused $e) {
            return ['installable' => false, 'would_make' => null, 'problems' => $this->mcp->reasons($e->reasons)];
        }
    }
}
