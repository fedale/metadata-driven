<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * archive_field: a field taken out of the application, or put back. Purging one, which cannot be
 * undone, is left to the console (metadata:purge).
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ArchiveFieldTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'archive_field';
    }

    public function title(): string
    {
        return 'Archive or restore a field';
    }

    public function description(): string
    {
        return 'Takes a field out of the application (archived: true, the default): nobody sees it any more, its values stay and come back with archived: false. Refused while a view, a form, a condition or a cascade uses it. Deleting it for good is done from the server\'s console only.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name.', 'maxLength' => 63],
                'field' => ['type' => 'string', 'description' => 'The field\'s name.', 'maxLength' => 63],
                'archived' => ['type' => 'boolean', 'description' => 'true to archive (the default), false to restore.'],
            ],
            'required' => ['object', 'field'],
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
        $this->mcp->administrator(true);
        $object = $this->mcp->object($arguments['object']);
        $field = McpModel::text($arguments['field']);
        $archived = false !== ($arguments['archived'] ?? true);
        $this->mcp->change(fn () => $archived ? $this->manager->archiveField($object->name, $field) : $this->manager->restoreField($object->name, $field));

        return McpModel::summary($this->mcp->object($object->name));
    }
}
