<?php

declare(strict_types=1);

namespace App\Module\Package\Infrastructure\Dbal;

use App\Module\Package\Application\Uninstall\LockTimeout;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(LockTimeout::class)]
final class DbalLockTimeout implements LockTimeout
{
    /** lock_not_available (the timeout) and deadlock_detected. */
    private const array STATES = ['55P03', '40P01'];

    public function __construct(
        private readonly Connection $connection,
        private readonly int $milliseconds = 5000,
    ) {
    }

    public function limit(): void
    {
        // Local: the setting ends with the transaction.
        $this->connection->executeStatement("SELECT set_config('lock_timeout', ?, true)", [(string) $this->milliseconds]);
    }

    public function isCauseOf(\Throwable $e): bool
    {
        for ($cause = $e; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof DriverException && \in_array($cause->getSQLState(), self::STATES, true)) {
                return true;
            }
        }

        return false;
    }
}
