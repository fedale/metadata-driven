<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * archive_object: an object taken out of the application, or put back. Purging one, which cannot
 * be undone, is left to the console (metadata:purge).
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ArchiveObjectTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'archive_object';
    }

    public function title(): string
    {
        return 'Archive or restore an object';
    }

    public function description(): string
    {
        return 'Takes an object out of the application (archived: true, the default): nobody sees it or its records any more, which stay and come back with archived: false. Refused while other objects relate to it. Deleting it for good is done from the server\'s console only.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name.', 'maxLength' => 63],
                'archived' => ['type' => 'boolean', 'description' => 'true to archive (the default), false to restore.'],
            ],
            'required' => ['object'],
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
        $archived = false !== ($arguments['archived'] ?? true);
        $this->mcp->change(fn () => $archived ? $this->manager->archiveObject($object->name) : $this->manager->restoreObject($object->name));

        return McpModel::summary($this->mcp->object($object->name));
    }
}
