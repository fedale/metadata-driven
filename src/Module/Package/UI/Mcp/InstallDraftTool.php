<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Fedale\PackageFormat\InvalidPackage;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * install_draft: the draft installed as a package, all or nothing.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class InstallDraftTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'install_draft';
    }

    public function title(): string
    {
        return 'Install a draft';
    }

    public function description(): string
    {
        return 'Installs a draft in this workspace as a package, all or nothing: its objects get their tables, its seeds their records (the sample records only with samples: true), its roles are made (assigned to no one), its workflows saved as drafts an admin activates. Call it only after preview_draft, once the person has agreed. Installed, the package is listed on the workspace\'s packages page; the draft stays.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'draft' => ['type' => 'string', 'description' => 'The draft\'s name, vendor/name.', 'maxLength' => 100],
                'samples' => ['type' => 'boolean', 'description' => 'Whether to load its sample records too (seeds of mode sample): ask the person first. False by default.'],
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
        // It adds to the workspace; nothing of it is overwritten (an install never touches what it does not own).
        return false;
    }

    public function call(array $arguments): array
    {
        $draft = $this->mcp->draft($this->mcp->owner(true), $arguments['draft'] ?? null);
        try {
            return ['installed' => McpDrafts::report($this->drafts->install($draft, true === ($arguments['samples'] ?? false)))];
        } catch (InvalidPackage $e) {
            throw new McpToolFailed('The draft is not valid: '.implode(' ', array_map(strval(...), $e->problems)), 0, $e);
        } catch (InstallRefused $e) {
            throw new McpToolFailed('The workspace refuses the install: '.implode(' ', $this->mcp->reasons($e->reasons)), 0, $e);
        }
    }
}
