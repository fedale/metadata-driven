<?php

declare(strict_types=1);

namespace App\Module\Portal\Infrastructure\Dbal;

use App\Module\Portal\Domain\Model\PortalLinkKind;
use App\Module\Portal\Domain\Repository\PortalLinkRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * portal_password_link, unqualified: found in the current workspace's data schema (search_path).
 */
final class DbalPortalLinkRepository implements PortalLinkRepository
{
    private const string TABLE = 'portal_password_link';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function replace(Uuid $identityId, string $tokenHash, PortalLinkKind $kind, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->connection->transactional(function (Connection $connection) use ($identityId, $tokenHash, $kind, $createdAt, $expiresAt): void {
            $connection->executeStatement('DELETE FROM '.self::TABLE.' WHERE identity_id = ? AND used_at IS NULL', [$identityId->toRfc4122()]);
            $connection->insert(self::TABLE, [
                'token_hash' => $tokenHash,
                'identity_id' => $identityId->toRfc4122(),
                'kind' => $kind->value,
                'created_at' => $createdAt,
                'expires_at' => $expiresAt,
            ], [
                'created_at' => Types::DATETIME_IMMUTABLE,
                'expires_at' => Types::DATETIME_IMMUTABLE,
            ]);
        });
    }

    public function pending(string $tokenHash, \DateTimeImmutable $now): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT identity_id, kind FROM '.self::TABLE.' WHERE token_hash = :hash AND used_at IS NULL AND expires_at > :now',
            ['hash' => $tokenHash, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
        if (false === $row || !\is_string($row['identity_id']) || !\is_string($row['kind'])) {
            return null;
        }

        return ['identity' => Uuid::fromString($row['identity_id']), 'kind' => PortalLinkKind::from($row['kind'])];
    }

    public function use(string $tokenHash, \DateTimeImmutable $now): bool
    {
        // One statement: of two requests with the same link, one only finds it unused.
        return 1 === $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET used_at = :now WHERE token_hash = :hash AND used_at IS NULL AND expires_at > :now',
            ['hash' => $tokenHash, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function hasPendingInvitation(Uuid $identityId, \DateTimeImmutable $now): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM '.self::TABLE.' WHERE identity_id = :id AND kind = :kind AND used_at IS NULL AND expires_at > :now',
            ['id' => $identityId->toRfc4122(), 'kind' => PortalLinkKind::Invitation->value, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }
}
