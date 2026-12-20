<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * get_draft: a draft's files.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class GetDraftTool implements McpTool
{
    public function __construct(
        private McpDrafts $mcp,
    ) {
    }

    public function name(): string
    {
        return 'get_draft';
    }

    public function title(): string
    {
        return 'Read a draft';
    }

    public function description(): string
    {
        return 'Gives the files of one of your drafts, by path, with their content; only the ones named in paths, when given.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'draft' => ['type' => 'string', 'description' => 'The draft\'s name, vendor/name.', 'maxLength' => 100],
                'paths' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 200], 'maxItems' => 200, 'description' => 'Only these files.'],
            ],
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
        $draft = $this->mcp->draft($this->mcp->owner(false), $arguments['draft'] ?? null);
        $files = $draft->files;
        if (\is_array($arguments['paths'] ?? null)) {
            $wanted = array_values(array_filter($arguments['paths'], is_string(...)));
            $missing = array_diff($wanted, array_keys($files));
            if ([] !== $missing) {
                throw new McpToolFailed(\sprintf('The draft has no file %s.', implode(', ', $missing)));
            }
            $files = array_intersect_key($files, array_flip($wanted));
        }

        return ['name' => $draft->name, 'files' => (object) $files];
    }
}
