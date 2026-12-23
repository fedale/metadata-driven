<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\User\Contract\Event\AccountEmailChanged;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A member's new email deletes the grants they gave applications, in every workspace: the codes
 * and tokens name the old address, inside the refresh tokens' encrypted payload too, so they
 * can't be moved; the member allows the applications again. Their keys and personal tokens
 * follow the new email (MoveKeysToNewEmail).
 */
#[AsEventListener]
final readonly class ForgetGrantsOnNewEmail
{
    public function __construct(
        private OAuthApps $apps,
        private Workspaces $workspaces,
        private WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountEmailChanged $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $this->sessions->within($workspace, function () use ($event): void {
                $this->apps->forgetAccount($event->email);
            });
        }
    }
}
