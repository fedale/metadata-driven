<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Draft;

use App\Module\User\Contract\Event\AccountDeleting;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A deleted account's drafts go with it, in every workspace (each in its own session): left, they
 * would be the drafts of whoever signs up with the address next.
 */
#[AsEventListener]
final readonly class ForgetDeletedAccountDrafts
{
    public function __construct(
        private PackageDrafts $drafts,
        private Workspaces $workspaces,
        private WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountDeleting $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $this->sessions->within($workspace, fn () => $this->drafts->forget($event->email));
        }
    }
}
