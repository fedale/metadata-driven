<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\User\Contract\Event\AccountDeleting;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A deleted account's personal tokens and the grants it gave applications go with it, and the
 * workspace keys it made are revoked, in every workspace (each in its own session). Both name it by email: left as they were, a token
 * would act as whoever signs up with the address next, once a workspace gives them api.tokens, and
 * a key would act again once they may give its role.
 */
#[AsEventListener]
final class ForgetDeletedAccountTokens
{
    public function __construct(
        private readonly ApiKeyManager $keys,
        private readonly OAuthApps $apps,
        private readonly Workspaces $workspaces,
        private readonly WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountDeleting $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $this->sessions->within($workspace, function () use ($event): void {
                $this->keys->forgetAccount($event->email);
                $this->apps->forgetAccount($event->email);
            });
        }
    }
}
