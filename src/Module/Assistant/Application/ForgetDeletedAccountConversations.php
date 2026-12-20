<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

use App\Module\User\Contract\Event\AccountDeleting;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A deleted account's conversations with the assistant go with it, in every workspace (each in
 * its own session).
 */
#[AsEventListener]
final readonly class ForgetDeletedAccountConversations
{
    public function __construct(
        private Conversations $conversations,
        private Workspaces $workspaces,
        private WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountDeleting $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $this->sessions->within($workspace, fn () => $this->conversations->forget($event->email));
        }
    }
}
