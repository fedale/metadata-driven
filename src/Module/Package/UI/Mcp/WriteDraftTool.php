<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\DraftRefused;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * write_draft: files of a draft written or removed, the draft made if new.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class WriteDraftTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'write_draft';
    }

    public function title(): string
    {
        return 'Write a draft';
    }

    public function description(): string
    {
        return 'Writes files of a draft package, making the draft if you have none of that name: each path given its YAML (or CSV) content, or removed with null; the other files stay. Paths: package.yaml, then a directory and a file, as objects/deal.yaml, seeds/company.yaml, roles/sales.yaml, navigation/acme.yaml. Nothing changes in the workspace until install_draft. Follow describe_platform for the format; validate_draft afterwards.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'draft' => ['type' => 'string', 'description' => 'The package\'s name, vendor/name (acme/crm): the manifest\'s id.', 'maxLength' => 100],
                'files' => ['type' => 'object', 'description' => 'Path => content, or null to remove the file.', 'additionalProperties' => ['type' => ['string', 'null'], 'maxLength' => PackageDrafts::MAX_FILE_BYTES]],
            ],
            'required' => ['draft', 'files'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // A draft only: the workspace is not touched.
        return false;
    }

    public function call(array $arguments): array
    {
        $owner = $this->mcp->owner(true);
        $changes = [];
        foreach (\is_array($arguments['files'] ?? null) ? $arguments['files'] : [] as $path => $content) {
            $changes[(string) $path] = \is_string($content) ? $content : null;
        }
        try {
            $draft = $this->drafts->write($owner, \is_string($arguments['draft'] ?? null) ? $arguments['draft'] : '', $changes);
        } catch (DraftRefused $e) {
            throw new McpToolFailed($e->getMessage(), 0, $e);
        }

        return ['name' => $draft->name, 'files' => array_keys($draft->files), 'bytes' => $draft->size()];
    }
}
