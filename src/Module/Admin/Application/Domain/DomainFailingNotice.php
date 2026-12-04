<?php

declare(strict_types=1);

namespace App\Module\Admin\Application\Domain;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Notification\Contract\Dto\NotificationMessage;
use App\Module\Notification\Contract\NotifierInterface;
use App\Shared\Workspace\WorkspaceDomainFailing;
use App\Shared\Workspace\WorkspaceDomains;
use App\Shared\Workspace\WorkspaceSessions;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells a workspace's super admins that its domain's TXT record is gone, while its grace period
 * leaves them time to publish it again: their bell, and their email if they chose it. Only they
 * can fix their DNS; the system admins see the state on the console.
 */
final class DomainFailingNotice
{
    public function __construct(
        private readonly WorkspaceSessions $sessions,
        private readonly WorkspaceRolesInterface $roles,
        private readonly NotifierInterface $notifier,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function __invoke(WorkspaceDomainFailing $event): void
    {
        $domain = $event->domain;
        $parameters = [
            '%domain%' => $domain->domain,
            '%record%' => $domain->recordName(),
            '%token%' => $domain->token,
            '%days%' => WorkspaceDomains::GRACE_DAYS,
        ];
        try {
            // In the workspace's session: its roles, its members, its notifications.
            $this->sessions->within($event->workspace, function () use ($parameters): void {
                $this->notifier->notify($this->roles->assigneesOf(Permissions::SUPER_ADMIN_ROLE), new NotificationMessage(
                    $this->translator->trans('domain.failing.title', $parameters),
                    $this->translator->trans('domain.failing.text', $parameters),
                ));
            });
        } catch (\Throwable $e) {
            // The domain's state is kept and shown on the console: a notice lost is not worth
            // failing the check of the other domains for.
            $this->logger->warning('The notice of the missing record of {domain} was not sent: {message}', ['domain' => $domain->domain, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
