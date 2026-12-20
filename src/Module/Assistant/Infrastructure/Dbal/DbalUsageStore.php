<?php

declare(strict_types=1);

namespace App\Module\Assistant\Infrastructure\Dbal;

use App\Module\Assistant\Domain\UsageStore;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;

/**
 * core.assistant_usage: a row per workspace and day, its id set by the trigger on insert.
 */
final readonly class DbalUsageStore implements UsageStore
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function count(int $tokens): void
    {
        if ($tokens < 1) {
            return;
        }
        $this->connection->executeStatement(
            \sprintf('INSERT INTO core.assistant_usage (day, tokens) SELECT CURRENT_DATE, ? WHERE %s IS NOT NULL
             ON CONFLICT (workspace_id, day) DO UPDATE SET tokens = core.assistant_usage.tokens + EXCLUDED.tokens', WorkspaceScope::CURRENT),
            [$tokens],
        );
    }

    public function thisMonth(): int
    {
        $tokens = $this->connection->fetchOne(
            \sprintf("SELECT COALESCE(SUM(tokens), 0) FROM core.assistant_usage WHERE workspace_id = %s AND day >= date_trunc('month', CURRENT_DATE)", WorkspaceScope::CURRENT),
        );

        return is_numeric($tokens) ? (int) $tokens : 0;
    }
}
