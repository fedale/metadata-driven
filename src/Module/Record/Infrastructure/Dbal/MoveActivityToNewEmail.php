<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Dbal;

use App\Module\User\Contract\Event\AccountEmailChanged;
use App\Shared\Workspace\WorkspaceSessions;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A member's new email: the records' history names them by it (shown by their current name), and
 * their background imports, which run as their creator and tell them when done, follow it.
 */
#[AsEventListener]
final readonly class MoveActivityToNewEmail
{
    /** table => the columns naming a member by email */
    private const array COLUMNS = [
        'record_activity' => ['actor'],
        'record_import' => ['created_by'],
    ];

    public function __construct(
        private Connection $connection,
        private WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountEmailChanged $event): void
    {
        // The system session: one statement per column, across every workspace's rows.
        $this->sessions->asSystem(function () use ($event): void {
            foreach (self::COLUMNS as $table => $columns) {
                foreach ($columns as $column) {
                    $this->connection->executeStatement(\sprintf('UPDATE core.%1$s SET %2$s = ? WHERE %2$s = ?', $table, $column), [$event->newEmail, $event->email]);
                }
            }
        });
    }
}
