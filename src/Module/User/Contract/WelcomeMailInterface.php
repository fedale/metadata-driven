<?php

declare(strict_types=1);

namespace App\Module\User\Contract;

use App\Module\User\Contract\Dto\PasswordReset;
use App\Shared\Mail\MailNotSent;
use App\Shared\Workspace\Workspace;

/**
 * The welcome link of an account an admin created (UserManagerInterface::createAccount()), by
 * email: from the console, a workspace's members page or the command line. The token is never
 * stored: the email is written where the account was created, the only place it is in hand.
 */
interface WelcomeMailInterface
{
    /**
     * The link's address, on the workspace's host (its domain once verified), or on the console's
     * for an account of no workspace: what the email links to, and what the page shows once.
     */
    public function link(PasswordReset $welcome, ?Workspace $workspace): string;

    /**
     * @param string $locale the creator's language: the new account has none yet
     *
     * @throws MailNotSent
     */
    public function send(PasswordReset $welcome, ?Workspace $workspace, string $locale): void;
}
