<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Application\Upgrade\ConflictView;
use App\Shared\Mcp\McpTool;
use Fedale\PackageFormat\InvalidPackage;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * preview_upgrade: what the draft would change in the package installed, as the packages page
 * shows it before an upgrade.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class PreviewUpgradeTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'preview_upgrade';
    }

    public function title(): string
    {
        return 'Preview a draft\'s upgrade';
    }

    public function description(): string
    {
        return 'Compares a draft with the installed package of the same name, and changes nothing. Gives the changes the upgrade would make, the conflicts (what both the draft and the workspace changed since the version installed: here, the workspace\'s; new, the draft\'s; null when one removed it), and the problems that refuse it (a package not installed from a draft, records or roles you may not change, a version not newer, or too small for what changed: labels take a patch, additions and settings a minor, a removal or a rename a major). upgradable is true when there is neither: the whole upgrade was then tried and rolled back. Show the person the conflicts, and let them choose: upgrade_draft takes a choice for each, and applies the upgrade once they agree.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['draft' => ['type' => 'string', 'description' => 'The draft\'s name, vendor/name: the installed package\'s.', 'maxLength' => 100]],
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
            $preview = $this->drafts->previewUpgrade($draft);
        } catch (InvalidPackage $e) {
            return ['upgradable' => false, 'from' => null, 'to' => null, 'changes' => [], 'conflicts' => [], 'problems' => array_map(strval(...), $e->problems)];
        }

        return [
            'upgradable' => [] === $preview->conflicts && [] === $preview->refusals,
            'from' => '' === $preview->from ? null : $preview->from,
            'to' => $preview->to,
            'changes' => $this->mcp->reasons($preview->changes),
            'conflicts' => array_map(fn (ConflictView $conflict): array => [
                'item' => $conflict->key,
                'what' => $this->mcp->reasons([$conflict->description])[0],
                'here' => $conflict->here,
                'new' => $conflict->there,
            ], $preview->conflicts),
            'problems' => $this->mcp->reasons($preview->refusals),
        ];
    }
}
