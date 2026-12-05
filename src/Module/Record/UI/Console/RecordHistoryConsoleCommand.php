<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Console;

use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Activity\HistoryChange;
use App\Module\Record\Application\Activity\HistoryEntry;
use App\Module\Record\Application\Activity\HistoryValue;
use App\Module\Record\Application\Activity\RecordHistory;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A record's history (docs/history.md) on the console, newest first: every field, no one being
 * signed in; a record deleted too. For the command's workspace.
 */
#[AsCommand(name: 'record:history', description: 'Print the history of a record: who created, changed and deleted it, which fields from what to what')]
final class RecordHistoryConsoleCommand
{
    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly RecordHistory $history,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The object, by its name')] string $object,
        #[Argument('The record\'s id')] string $id,
        #[Option('How many lines, the newest')] int $limit = 50,
    ): int {
        try {
            $definition = $this->metadata->getObject($object);
        } catch (ObjectDefinitionNotFound $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        if ($limit < 1) {
            $io->error('Print one line at least.');

            return Command::INVALID;
        }
        $id = $definition->keyType->normalize($id) ?? $id;
        $page = $this->history->page($definition, $id, 0, $limit);
        if ([] === $page->entries) {
            $io->note(\sprintf('No change recorded for the %s %s.', $definition->name, $id));

            return Command::SUCCESS;
        }
        $io->table(['When', 'Action', 'Who', 'Through', 'Changes'], array_map(self::row(...), $page->entries));
        if (null !== $page->next) {
            $io->note(\sprintf('Older lines left out: --limit=%d shows more.', $limit * 2));
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private static function row(HistoryEntry $entry): array
    {
        $activity = $entry->activity;
        $through = $activity->path->value.(null === $activity->pathLabel ? '' : ' '.$activity->pathLabel);

        return [
            $activity->changedAt->format('Y-m-d H:i:s'),
            $activity->action->value,
            $activity->actor ?? 'no one',
            $through,
            implode("\n", array_map(self::change(...), $entry->changes)),
        ];
    }

    private static function change(HistoryChange $change): string
    {
        $text = match ($change->kind) {
            HistoryChange::SECRET => 'changed',
            HistoryChange::LINKS => trim(implode(' ', [
                ...array_map(static fn (HistoryValue $value): string => '+'.self::value($value), $change->added),
                ...array_map(static fn (HistoryValue $value): string => '-'.self::value($value), $change->removed),
            ])),
            HistoryChange::CHANGE => self::value($change->old).' -> '.self::value($change->new),
            default => self::value($change->new),
        };

        return $change->label.': '.$text.(null === $change->transition ? '' : ' (transition '.$change->transition.')');
    }

    private static function value(?HistoryValue $value): string
    {
        return match ($value?->kind) {
            null, HistoryValue::EMPTY => '(empty)',
            HistoryValue::HIDDEN => '(hidden)',
            HistoryValue::GONE => '(deleted)',
            HistoryValue::BOOLEAN => true === $value->value ? 'yes' : 'no',
            default => \is_string($value->value) ? $value->value : '',
        };
    }
}
