<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\User\Contract\Event\AccountPasswordChanged;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A member's new password (changed, or reset through a link) deletes the grants they gave
 * applications, in every workspace (each in its own session, the OAuth tables being scoped to
 * one): a reset is how an account is taken back, and an application allowed by whoever held it
 * would otherwise keep acting for it. The member allows them again. As a portal identity's new
 * password does (OAuthApps::onPortalPasswordChanged()).
 *
 * A reset through a link revokes their personal API tokens too: whoever held the account may
 * have made one, and it would go on acting for the member. A password changed after the current
 * one keeps them: the member was signed in, each token is listed on their account page and
 * revoked there one by one.
 */
#[AsEventListener]
final class ForgetGrantsOnNewPassword
{
    public function __construct(
        private readonly OAuthApps $apps,
        private readonly ApiKeyManager $keys,
        private readonly Workspaces $workspaces,
        private readonly WorkspaceSessions $sessions,
    ) {
    }

    public function __invoke(AccountPasswordChanged $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $this->sessions->within($workspace, function () use ($event): void {
                $this->apps->forgetAccount($event->email);
                if ($event->reset) {
                    $this->keys->revokeOwnedBy($event->email);
                }
            });
        }
    }
}
