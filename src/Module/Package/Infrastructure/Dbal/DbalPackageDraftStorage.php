<?php

declare(strict_types=1);

namespace App\Module\Package\Infrastructure\Dbal;

use App\Module\Package\Domain\Draft\PackageDraft;
use App\Module\Package\Domain\Draft\PackageDraftStorage;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * core.package_draft: the current workspace's rows (its id set by the trigger on insert).
 */
#[AsAlias(PackageDraftStorage::class)]
final readonly class DbalPackageDraftStorage implements PackageDraftStorage
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function owned(string $owner): array
    {
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT id, owner, name, files, created_at, updated_at FROM core.package_draft WHERE workspace_id = %s AND owner = ? ORDER BY name', WorkspaceScope::CURRENT),
            [$owner],
        );

        return array_map(self::draft(...), $rows);
    }

    public function find(string $owner, string $name): ?PackageDraft
    {
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT id, owner, name, files, created_at, updated_at FROM core.package_draft WHERE workspace_id = %s AND owner = ? AND name = ?', WorkspaceScope::CURRENT),
            [$owner, $name],
        );

        return false === $row ? null : self::draft($row);
    }

    public function save(PackageDraft $draft): void
    {
        $files = json_encode((object) $draft->files, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $updated = $this->connection->executeStatement(
            \sprintf('UPDATE core.package_draft SET files = ?, updated_at = ? WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT),
            [$files, $draft->updatedAt->format(self::TIME_FORMAT), $draft->id],
        );
        if (0 === $updated) {
            $this->connection->insert('core.package_draft', [
                'id' => $draft->id,
                'owner' => $draft->owner,
                'name' => $draft->name,
                'files' => $files,
                'created_at' => $draft->createdAt->format(self::TIME_FORMAT),
                'updated_at' => $draft->updatedAt->format(self::TIME_FORMAT),
            ]);
        }
    }

    public function delete(string $owner, string $name): bool
    {
        return 0 < $this->connection->executeStatement(
            \sprintf('DELETE FROM core.package_draft WHERE workspace_id = %s AND owner = ? AND name = ?', WorkspaceScope::CURRENT),
            [$owner, $name],
        );
    }

    public function forget(string $owner): void
    {
        $this->connection->executeStatement(
            \sprintf('DELETE FROM core.package_draft WHERE workspace_id = %s AND owner = ?', WorkspaceScope::CURRENT),
            [$owner],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function draft(array $row): PackageDraft
    {
        $decoded = json_decode(\is_string($row['files']) ? $row['files'] : '{}', true, 512, \JSON_THROW_ON_ERROR);
        $files = [];
        foreach (\is_array($decoded) ? $decoded : [] as $path => $content) {
            $files[(string) $path] = \is_string($content) ? $content : '';
        }
        ksort($files);

        return new PackageDraft(
            self::text($row['id']),
            self::text($row['owner']),
            self::text($row['name']),
            $files,
            new \DateTimeImmutable(self::text($row['created_at'])),
            new \DateTimeImmutable(self::text($row['updated_at'])),
        );
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
