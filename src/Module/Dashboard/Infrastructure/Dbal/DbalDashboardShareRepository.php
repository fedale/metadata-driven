<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Infrastructure\Dbal;

use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardShare;
use App\Module\Dashboard\Domain\Model\ReceivedDashboard;
use App\Module\Dashboard\Domain\Repository\DashboardShareRepository;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

/**
 * core.personal_dashboard_share: the current workspace's rows, deleted with the dashboard and with
 * the membership of the member, by the database.
 */
#[AsAlias(DashboardShareRepository::class)]
final readonly class DbalDashboardShareRepository implements DashboardShareRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function of(string $dashboardId): array
    {
        return array_map(static fn (array $row): DashboardShare => new DashboardShare(
            self::text($row['id']),
            null === $row['email'] ? null : self::text($row['email']),
            null === $row['role'] ? null : self::text($row['role']),
        ), $this->connection->fetchAllAssociative(\sprintf(<<<'SQL'
            SELECT s.id, u.email, s.role
            FROM core.personal_dashboard_share s LEFT JOIN core.app_user u ON u.id = s.user_id
            WHERE s.workspace_id = %s AND s.dashboard_id = ?
            ORDER BY u.email NULLS LAST, s.role
            SQL, WorkspaceScope::CURRENT), [$dashboardId]));
    }

    public function shareWithMember(string $dashboardId, string $email): void
    {
        $this->connection->executeStatement(\sprintf(<<<'SQL'
            INSERT INTO core.personal_dashboard_share (id, workspace_id, dashboard_id, user_id)
            SELECT ?, m.workspace_id, ?, m.user_id
            FROM core.workspace_membership m JOIN core.app_user u ON u.id = m.user_id
            WHERE m.workspace_id = %s AND u.email = ?
            ON CONFLICT DO NOTHING
            SQL, WorkspaceScope::CURRENT), [Uuid::v7()->toRfc4122(), $dashboardId, $email]);
    }

    public function shareWithRole(string $dashboardId, string $role): void
    {
        $this->connection->executeStatement(
            \sprintf('INSERT INTO core.personal_dashboard_share (id, workspace_id, dashboard_id, role) VALUES (?, %s, ?, ?) ON CONFLICT DO NOTHING', WorkspaceScope::CURRENT),
            [Uuid::v7()->toRfc4122(), $dashboardId, $role],
        );
    }

    public function stop(string $dashboardId, string $shareId): void
    {
        $this->connection->executeStatement(
            \sprintf('DELETE FROM core.personal_dashboard_share WHERE workspace_id = %s AND dashboard_id = ? AND id = ?', WorkspaceScope::CURRENT),
            [$dashboardId, $shareId],
        );
    }

    public function roles(): array
    {
        return array_map(self::text(...), $this->connection->fetchFirstColumn(
            \sprintf('SELECT DISTINCT role FROM core.personal_dashboard_share WHERE workspace_id = %s AND role IS NOT NULL ORDER BY role', WorkspaceScope::CURRENT),
        ));
    }

    public function receivedBy(string $email, array $roles): array
    {
        return array_map(static fn (array $row): ReceivedDashboard => new ReceivedDashboard(
            Dashboard::personal(
                self::text($row['id']),
                self::text($row['source']),
                new \DateTimeImmutable(self::text($row['created_at'])),
                new \DateTimeImmutable(self::text($row['updated_at'])),
            ),
            self::text($row['owner']),
        ), $this->connection->fetchAllAssociative(\sprintf(<<<'SQL'
            SELECT d.id, d.source, d.created_at, d.updated_at, o.email AS owner
            FROM core.personal_dashboard d
            JOIN core.app_user o ON o.id = d.user_id
            JOIN core.workspace_membership m ON m.workspace_id = d.workspace_id
            JOIN core.app_user u ON u.id = m.user_id AND u.email = :email
            WHERE d.workspace_id = %s AND d.user_id <> u.id AND EXISTS (
                SELECT 1 FROM core.personal_dashboard_share s
                WHERE s.workspace_id = d.workspace_id AND s.dashboard_id = d.id AND (s.user_id = u.id OR s.role IN (:roles))
            )
            ORDER BY d.id
            SQL, WorkspaceScope::CURRENT), ['email' => $email, 'roles' => $roles], ['roles' => ArrayParameterType::STRING]));
    }

    public function renameRole(string $role, string $newName): void
    {
        $this->connection->executeStatement(
            \sprintf('UPDATE core.personal_dashboard_share SET role = ? WHERE workspace_id = %s AND role = ?', WorkspaceScope::CURRENT),
            [$newName, $role],
        );
    }

    public function forgetRole(string $role): void
    {
        $this->connection->executeStatement(
            \sprintf('DELETE FROM core.personal_dashboard_share WHERE workspace_id = %s AND role = ?', WorkspaceScope::CURRENT),
            [$role],
        );
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
