<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Package\Application\Draft\PackageDrafts;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * validate_draft: the draft checked against the format, as metadata:package:validate.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ValidateDraftTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
        private PackageDrafts $drafts,
    ) {
    }

    public function name(): string
    {
        return 'validate_draft';
    }

    public function title(): string
    {
        return 'Validate a draft';
    }

    public function description(): string
    {
        return 'Checks a draft against the package format: each file\'s structure against its kind\'s schema, the field types and their settings, the ids and every reference between items. Gives each problem with its file and where in it ("objects/deal.yaml: spec.fields.1.settings.target: ..."); valid true when there is none. Whether it fits this workspace is preview_draft\'s.';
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
        return true;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $problems = $this->drafts->problems($this->mcp->draft($this->mcp->owner(false), $arguments['draft'] ?? null));

        return ['valid' => [] === $problems, 'problems' => $problems];
    }
}
