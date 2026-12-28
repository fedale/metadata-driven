<?php

declare(strict_types=1);

namespace App\Module\Messaging\Application;

use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\User\Contract\Event\AccountDeleting;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A deleted account's conversations nobody else is in go with it, in every workspace. In the others
 * the database takes it out with the account, and leaves its messages without an author.
 */
#[AsEventListener]
final readonly class ForgetDeletedAccount
{
    public function __construct(
        private ConversationRepository $conversations,
        private WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountDeleting $event): void
    {
        $this->sessions->asSystem(fn () => $this->conversations->deleteAloneIn($event->userId));
    }
}
