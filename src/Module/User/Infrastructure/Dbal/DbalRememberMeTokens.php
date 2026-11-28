<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Dbal;

use App\Module\User\Application\Session\RememberMeTokens;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * core.rememberme_token, the table of Symfony's DoctrineTokenProvider (security.yaml): its columns
 * are Symfony's, lastUsed unquoted (lastused).
 */
final class DbalRememberMeTokens implements RememberMeTokens
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function delete(string $series): void
    {
        $this->connection->executeStatement('DELETE FROM core.rememberme_token WHERE series = ?', [$series]);
    }

    public function deleteFor(string $email): void
    {
        $this->connection->executeStatement('DELETE FROM core.rememberme_token WHERE username = ?', [$email]);
    }

    public function deleteUnusedSince(\DateTimeImmutable $before): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM core.rememberme_token WHERE lastUsed < ?',
            [$before],
            [Types::DATETIME_IMMUTABLE],
        );
    }
}
