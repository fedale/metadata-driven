<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Infrastructure\Dbal;

use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * core.personal_dashboard: the current workspace's rows, each with the account of its owner, so
 * that a new email changes nothing. They are deleted with the membership, by the database.
 */
#[AsAlias(PersonalDashboardRepository::class)]
final readonly class DbalPersonalDashboardRepository implements PersonalDashboardRepository
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s';
    private const string OWNER = '(SELECT u.id FROM core.app_user u WHERE u.email = :email)';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function ownedBy(string $email): array
    {
        return $this->select('user_id = '.self::OWNER, ['email' => $email]);
    }

    public function find(string $email, string $id): ?Dashboard
    {
        return $this->select('id = :id AND user_id = '.self::OWNER, ['id' => $id, 'email' => $email])[0] ?? null;
    }

    public function all(): array
    {
        return $this->select('TRUE', []);
    }

    public function add(string $email, Dashboard $dashboard): void
    {
        $added = $this->connection->executeStatement(
            \sprintf(<<<'SQL'
                INSERT INTO core.personal_dashboard (id, workspace_id, user_id, source, created_at, updated_at)
                SELECT :id, m.workspace_id, m.user_id, :source, :created, :updated
                FROM core.workspace_membership m WHERE m.workspace_id = %s AND m.user_id = %s
                SQL, WorkspaceScope::CURRENT, self::OWNER),
            [
                'id' => $dashboard->id,
                'source' => $dashboard->source,
                'created' => $dashboard->createdAt->format(self::TIME_FORMAT),
                'updated' => $dashboard->updatedAt->format(self::TIME_FORMAT),
                'email' => $email,
            ],
        );
        if (0 === $added) {
            throw new \LogicException('Only a member of the workspace has dashboards of their own.');
        }
    }

    public function save(Dashboard $dashboard): void
    {
        $this->connection->executeStatement(
            \sprintf('UPDATE core.personal_dashboard SET source = ?, updated_at = ? WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT),
            [$dashboard->source, $dashboard->updatedAt->format(self::TIME_FORMAT), $dashboard->id],
        );
    }

    public function delete(string $email, string $id): void
    {
        $this->connection->executeStatement(
            \sprintf('DELETE FROM core.personal_dashboard WHERE workspace_id = %s AND id = :id AND user_id = %s', WorkspaceScope::CURRENT, self::OWNER),
            ['id' => $id, 'email' => $email],
        );
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<Dashboard>
     */
    private function select(string $where, array $parameters): array
    {
        return array_map(static fn (array $row): Dashboard => Dashboard::personal(
            self::text($row['id']),
            self::text($row['source']),
            new \DateTimeImmutable(self::text($row['created_at'])),
            new \DateTimeImmutable(self::text($row['updated_at'])),
        ), $this->connection->fetchAllAssociative(
            \sprintf('SELECT id, source, created_at, updated_at FROM core.personal_dashboard WHERE workspace_id = %s AND %s ORDER BY id', WorkspaceScope::CURRENT, $where),
            $parameters,
        ));
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
