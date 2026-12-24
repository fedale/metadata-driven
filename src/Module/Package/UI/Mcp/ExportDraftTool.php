<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\DraftRefused;
use App\Module\Package\Application\Draft\InstalledPackageDrafts;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * export_draft: an installed package written back as a draft, to write its next version.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ExportDraftTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
        private InstalledPackageDrafts $installed,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'export_draft';
    }

    public function title(): string
    {
        return 'Export a package to a draft';
    }

    public function description(): string
    {
        return 'Writes a package installed from a draft back into a draft of yours, to write its next version: its items as the workspace holds them now, what was changed by hand included (changed_here), its seeds as installed. The fields and views added by hand to its objects are not the package\'s (left_out): an upgrade never touches them, and a new field may not take their name. The workspace is not touched. Then change the files with write_draft, raise spec.version in package.yaml, and run preview_upgrade.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'package' => ['type' => 'string', 'description' => 'The installed package\'s name, vendor/name (describe_platform names them): the draft\'s name too.', 'maxLength' => 100],
                'replace' => ['type' => 'boolean', 'description' => 'Replace the draft of that name you already have, its files lost.'],
            ],
            'required' => ['package'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // With replace, the draft of that name is gone.
        return true;
    }

    public function call(array $arguments): array
    {
        $owner = $this->mcp->owner(true);
        try {
            $exported = $this->installed->export($owner, \is_string($arguments['package'] ?? null) ? $arguments['package'] : '', true === ($arguments['replace'] ?? false));
        } catch (DraftRefused $e) {
            throw new McpToolFailed($e->getMessage(), 0, $e);
        }

        return [
            'name' => $exported->draft->name,
            'installed_version' => $exported->version,
            'files' => array_keys($exported->draft->files),
            'changed_here' => $this->mcp->reasons($exported->changedHere),
            'left_out' => $exported->leftOut,
            // An item pointed by hand at one of the workspace's own, which no package can name.
            'problems' => $this->drafts->problems($exported->draft),
        ];
    }
}
