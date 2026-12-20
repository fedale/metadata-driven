<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Record\Application\Activity\RecordHistory;
use App\Module\Record\UI\Api\HistoryJson;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * record_history: a record's history, newest first, as the REST API gives it.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class RecordHistoryTool implements McpTool
{
    public const int MAX_LIMIT = 50;

    public function __construct(
        private McpObjects $objects,
        private RecordHistory $history,
    ) {
    }

    public function name(): string
    {
        return 'record_history';
    }

    public function title(): string
    {
        return 'Record history';
    }

    public function description(): string
    {
        return 'Gives the history of a record, newest first: who changed it, when, through what (a page, an import, a workflow, the API...), and the changes of the fields you may read, old and new values. Paged: "next" is the offset of the next page, null on the last.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64],
                'id' => ['type' => 'string', 'description' => 'The record\'s id.', 'maxLength' => 64],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Lines a page, 20 by default.'],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Where the page starts: the "next" of the page before.'],
            ],
            'required' => ['object', 'id'],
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
        $object = $this->objects->object(McpObjects::text($arguments['object']));
        $record = $this->objects->record($object, McpObjects::text($arguments['id']));
        $page = $this->history->page($object, $record->id, \is_int($arguments['offset'] ?? null) ? $arguments['offset'] : 0, \is_int($arguments['limit'] ?? null) ? $arguments['limit'] : 20);

        return ['entries' => array_map(HistoryJson::entry(...), $page->entries), 'next' => $page->next];
    }
}
