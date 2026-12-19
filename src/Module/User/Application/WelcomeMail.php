<?php

declare(strict_types=1);

namespace App\Module\User\Application;

use App\Module\Preference\Contract\FormatsInterface;
use App\Module\User\Contract\Dto\PasswordReset;
use App\Module\User\Contract\WelcomeMailInterface;
use App\Shared\Mail\Mail;
use App\Shared\Mail\Mailer;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceUrls;

final class WelcomeMail implements WelcomeMailInterface
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly WorkspaceUrls $urls,
        private readonly FormatsInterface $formats,
    ) {
    }

    public function link(PasswordReset $welcome, ?Workspace $workspace): string
    {
        // The reset's page serves the welcome link too (PasswordResetController); accounts are
        // global, so it answers on any host, the console's included.
        $path = '/password/reset/'.$welcome->token;

        return null === $workspace ? $this->urls->ofConsole($path) : $this->urls->ofWorkspace($workspace, $path);
    }

    public function send(PasswordReset $welcome, ?Workspace $workspace, string $locale): void
    {
        $this->mailer->send(new Mail(
            $welcome->email,
            'welcome',
            'welcome.subject',
            ['%workspace%' => null === $workspace ? '' : $workspace->name],
            [
                'workspace' => $workspace?->name,
                'account_email' => $welcome->email,
                'link' => $this->link($welcome, $workspace),
                'expires_at' => $welcome->expiresAt,
                // The workspace's formats, or the system's: the account has chosen none yet.
                'formats' => $this->formats->forAccount([], $locale),
            ],
            $locale,
            $workspace?->name,
        ));
    }
}
