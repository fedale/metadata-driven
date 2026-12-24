<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Application\Upgrade\Strategy;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Fedale\PackageFormat\InvalidPackage;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * upgrade_draft: the draft as the next version of the package installed, all or nothing, each
 * conflict decided by the person.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class UpgradeDraftTool implements McpTool
{
    /** What the person chooses, in the words of preview_upgrade's conflicts. */
    private const array CHOICES = ['here' => Strategy::Keep, 'new' => Strategy::Overwrite];

    public function __construct(
        private McpDrafts $mcp,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'upgrade_draft';
    }

    public function title(): string
    {
        return 'Upgrade a package to a draft';
    }

    public function description(): string
    {
        return 'Upgrades the installed package of the draft\'s name to the draft, all or nothing: what preview_upgrade says it would change. Only a package installed from a draft. Call it only after preview_upgrade, once the person has agreed to the changes. Every conflict needs their choice, in choices: the item as preview_upgrade names it, then "here" to keep the workspace\'s version or "new" to take the draft\'s, which replaces what was changed here. Ask them for each one, never choose for them; without a choice nothing is upgraded. What the draft no longer has is archived with its data (objects, fields), deleted (views, forms, seeded records) or left to the workspace (roles, and workflows, stopped); a new or changed workflow is a draft an admin activates. The records and roles it changes need your rights on them.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'draft' => ['type' => 'string', 'description' => 'The draft\'s name, vendor/name: the installed package\'s.', 'maxLength' => 100],
                'choices' => [
                    'type' => 'object',
                    'description' => 'The item of each conflict of preview_upgrade => "here" or "new".',
                    'additionalProperties' => ['type' => 'string', 'enum' => array_keys(self::CHOICES)],
                ],
            ],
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
        // It replaces, archives and deletes.
        return true;
    }

    public function call(array $arguments): array
    {
        $draft = $this->mcp->draft($this->mcp->owner(true), $arguments['draft'] ?? null);
        $choices = [];
        foreach (\is_array($arguments['choices'] ?? null) ? $arguments['choices'] : [] as $item => $choice) {
            $choices[(string) $item] = self::CHOICES[\is_string($choice) ? $choice : ''] ?? throw new McpToolFailed(\sprintf('"%s": choose "here" or "new".', $item));
        }
        try {
            $report = $this->drafts->upgrade($draft, $choices);
        } catch (InvalidPackage $e) {
            throw new McpToolFailed('The draft is not valid: '.implode(' ', array_map(strval(...), $e->problems)), 0, $e);
        } catch (UpgradeRefused $e) {
            throw new McpToolFailed(($e->conflicts ? 'Nothing was upgraded, the person has to choose: ' : 'The workspace refuses the upgrade, nothing was changed: ').implode(' ', $this->mcp->reasons($e->reasons)), 0, $e);
        }

        return [
            'upgraded' => $report->name.' '.$report->to,
            'from' => $report->from,
            'changes' => $this->mcp->reasons($report->applied),
            'kept' => $this->mcp->reasons($report->kept),
        ];
    }
}
