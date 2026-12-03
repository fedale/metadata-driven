<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Writes the lines of the `system_admin` channel (MonologSystemAdminLog) to core.system_admin_log,
 * for the console's log page.
 *
 * On the application's connection, in the transaction the action runs in, if any: a line saying an
 * action was done goes with a rollback that undoes the action, which is right; a refusal is
 * recorded once its transaction is gone. The JSON file of the same channel keeps every line.
 */
final class SystemAdminLogTableHandler extends AbstractProcessingHandler
{
    public function __construct(private readonly SystemAdminLogTable $table)
    {
        parent::__construct(Level::Notice);
    }

    protected function write(LogRecord $record): void
    {
        $context = $record->context;
        $workspace = $context['workspace'] ?? null;

        $this->table->insert(
            $record->datetime,
            self::text($context['actor'] ?? null),
            self::text($context['action'] ?? null),
            self::text($context['outcome'] ?? null),
            \is_array($workspace) && \is_string($workspace['id'] ?? null) && \is_string($workspace['slug'] ?? null) ? ['id' => $workspace['id'], 'slug' => $workspace['slug']] : null,
            self::map($context['subject'] ?? null),
            self::map($context['details'] ?? null),
            self::map($context['source'] ?? null),
        );
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
