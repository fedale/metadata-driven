<?php

declare(strict_types=1);

namespace App\Module\Notification\Application;

use App\Module\User\Contract\Event\AccountDeleting;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A deleted account's notifications go with it, in every workspace (the system session's).
 */
#[AsEventListener]
final class ForgetDeletedAccount
{
    public function __construct(
        private readonly NotificationStore $notifications,
        private readonly WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountDeleting $event): void
    {
        $this->sessions->asSystem(fn (): int => $this->notifications->deleteFor($event->email));
    }
}
