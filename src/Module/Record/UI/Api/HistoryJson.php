<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Record\Application\Activity\HistoryChange;
use App\Module\Record\Application\Activity\HistoryEntry;
use App\Module\Record\Application\Activity\HistoryValue;

/**
 * A line of a record's history, as the REST API and the MCP server give it: who, when, through
 * what, and the changes its reader may see.
 */
final class HistoryJson
{
    /**
     * @return array<string, mixed>
     */
    public static function entry(HistoryEntry $entry): array
    {
        $activity = $entry->activity;

        return [
            'id' => $activity->id,
            'action' => $activity->action->value,
            'at' => $activity->changedAt->format(\DATE_ATOM),
            'actor' => $activity->actor,
            'actorLabel' => $entry->actor,
            'path' => $activity->path->value,
            'pathLabel' => $entry->pathLabel,
            'changes' => array_map(static fn (HistoryChange $change): array => array_filter([
                'field' => $change->field,
                'label' => $change->label,
                'kind' => $change->kind,
                'old' => null === $change->old ? null : self::historyValue($change->old),
                'new' => null === $change->new ? null : self::historyValue($change->new),
                'added' => HistoryChange::LINKS === $change->kind ? array_map(self::historyValue(...), $change->added) : null,
                'removed' => HistoryChange::LINKS === $change->kind ? array_map(self::historyValue(...), $change->removed) : null,
                'transition' => $change->transition,
            ], static fn (mixed $value): bool => null !== $value), $entry->changes),
        ];
    }

    /**
     * @return array{kind: string, value: string|bool|null}
     */
    private static function historyValue(HistoryValue $value): array
    {
        return ['kind' => $value->kind, 'value' => $value->value];
    }
}
