<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

use App\Module\User\Contract\Event\AccountDeleting;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A deleted account's personal tokens go with it, in every workspace (each in its own session). A
 * token names its owner by email: left behind, it would act as whoever signs up with the address
 * next, once a workspace gives them api.tokens.
 */
#[AsEventListener]
final class ForgetDeletedAccountTokens
{
    public function __construct(
        private readonly ApiKeyManager $keys,
        private readonly Workspaces $workspaces,
        private readonly WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountDeleting $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $this->sessions->within($workspace, fn (): int => $this->keys->forgetOwner($event->email));
        }
    }
}
