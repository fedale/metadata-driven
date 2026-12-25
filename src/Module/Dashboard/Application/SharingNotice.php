<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Notification\Contract\Dto\NotificationMessage;
use App\Module\Notification\Contract\NotifierInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\CurrentWorkspace;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells members that a dashboard is now shared with them: who shares it, and a link to it.
 */
final readonly class SharingNotice
{
    public function __construct(
        private NotifierInterface $notifier,
        private UserManagerInterface $users,
        private CurrentWorkspace $workspace,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $emails any that is no active member is left out
     */
    public function send(Dashboard $dashboard, string $owner, array $emails): void
    {
        if ([] === $emails) {
            return;
        }
        try {
            $name = $owner;
            $byLocale = [];
            foreach ($this->users->members($this->workspace->id()) as $member) {
                if ($member->email === $owner) {
                    $name = $member->displayName;
                }
                if (\in_array($member->email, $emails, true)) {
                    $byLocale[$member->locale ?? ''][] = $member->email;
                }
            }
            $parameters = ['%name%' => $name, '%label%' => DashboardYaml::saved($dashboard)->label];
            $link = $this->urls->generate('dashboard_show', ['name' => $dashboard->id]);
            foreach ($byLocale as $locale => $recipients) {
                // Who chose no language gets the one of who shares: the best guess there is.
                $trans = fn (string $key): string => $this->translator->trans($key, $parameters, null, '' === $locale ? null : $locale);
                $this->notifier->notify($recipients, new NotificationMessage(
                    $trans('dashboard.sharing.notify.title'),
                    $trans('dashboard.sharing.notify.text'),
                    $link,
                    $trans('dashboard.sharing.notify.origin'),
                ));
            }
        } catch (\Throwable $e) {
            // It is shared, and listed among theirs: a notification lost is not worth failing for.
            $this->logger->warning('The notification of the shared dashboard {id} was not sent: {message}', ['id' => $dashboard->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
