<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Infrastructure\Dbal;

use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * core.dashboard: the current workspace's rows (its id set by the trigger on insert).
 */
#[AsAlias(DashboardRepository::class)]
final readonly class DbalDashboardRepository implements DashboardRepository
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function all(): array
    {
        return array_map(self::dashboard(...), $this->connection->fetchAllAssociative(
            \sprintf('SELECT id, name, source, created_at, updated_at FROM core.dashboard WHERE workspace_id = %s ORDER BY name', WorkspaceScope::CURRENT),
        ));
    }

    public function find(string $name): ?Dashboard
    {
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT id, name, source, created_at, updated_at FROM core.dashboard WHERE workspace_id = %s AND name = ?', WorkspaceScope::CURRENT),
            [$name],
        );

        return false === $row ? null : self::dashboard($row);
    }

    public function save(Dashboard $dashboard): void
    {
        $updated = $this->connection->executeStatement(
            \sprintf('UPDATE core.dashboard SET name = ?, source = ?, updated_at = ? WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT),
            [$dashboard->name, $dashboard->source, $dashboard->updatedAt->format(self::TIME_FORMAT), $dashboard->id],
        );
        if (0 === $updated) {
            $this->connection->insert('core.dashboard', [
                'id' => $dashboard->id,
                'name' => $dashboard->name,
                'source' => $dashboard->source,
                'created_at' => $dashboard->createdAt->format(self::TIME_FORMAT),
                'updated_at' => $dashboard->updatedAt->format(self::TIME_FORMAT),
            ]);
        }
    }

    public function delete(string $name): void
    {
        $this->connection->executeStatement(
            \sprintf('DELETE FROM core.dashboard WHERE workspace_id = %s AND name = ?', WorkspaceScope::CURRENT),
            [$name],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function dashboard(array $row): Dashboard
    {
        return new Dashboard(
            self::text($row['id']),
            self::text($row['name']),
            self::text($row['source']),
            new \DateTimeImmutable(self::text($row['created_at'])),
            new \DateTimeImmutable(self::text($row['updated_at'])),
        );
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
