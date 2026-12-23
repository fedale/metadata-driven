<?php

declare(strict_types=1);

namespace App\Module\Workflow\Infrastructure\Dbal;

use App\Module\User\Contract\Event\AccountEmailChanged;
use App\Shared\Workspace\WorkspaceSessions;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A member's new email: the workflow versions they activated (which act on their rights), the runs
 * they triggered (a waiting run resumes as its trigger), and who made a workflow, a secret or a
 * webhook follow it. An email typed in a workflow's definition (a member to notify) is the
 * admin's to change.
 */
#[AsEventListener]
final readonly class MoveWorkflowsToNewEmail
{
    /** table => the columns naming a member by email */
    private const array COLUMNS = [
        'workflow_version' => ['activated_by'],
        'workflow_run' => ['triggered_by'],
        'workflow' => ['created_by'],
        'workflow_secret' => ['updated_by'],
        'workflow_webhook' => ['made_by'],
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
