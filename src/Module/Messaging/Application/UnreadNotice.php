<?php

declare(strict_types=1);

namespace App\Module\Messaging\Application;

use App\Module\Messaging\Application\Message\NotifyMentions;
use App\Module\Messaging\Application\Message\NotifyUnread;
use App\Module\Messaging\Domain\Model\ReferenceTokens;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\Notification\Contract\Dto\NotificationMessage;
use App\Module\Notification\Contract\NotifierInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Transaction\TransactionRunner;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The bell, and the email for those who chose it, of whoever has not read a message yet: once for
 * each conversation until they read it, however many messages come. It says who wrote, never what:
 * an email outlives a message deleted, and leaves the workspace. A member mentioned is told at once
 * instead, of each message that mentions them.
 */
#[AsMessageHandler]
final readonly class UnreadNotice
{
    public function __construct(
        private ConversationRepository $conversations,
        private MessagingAccess $access,
        private NotifierInterface $notifier,
        private UserManagerInterface $users,
        private TransactionRunner $transactions,
        private CurrentWorkspace $workspace,
        private Workspaces $workspaces,
        private WorkspaceSessions $sessions,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(NotifyUnread|NotifyMentions $unread): void
    {
        // Told and notified together: a failure is tried again as if nothing was done.
        $work = fn () => $this->transactions->run(fn () => $this->tell($unread));
        if ($this->workspace->isSelected() && $this->workspace->id() === $unread->workspaceId) {
            $work();

            return;
        }
        $workspace = $this->workspaces->byId($unread->workspaceId);
        if (null !== $workspace) {
            $this->sessions->within($workspace, $work);
        }
    }

    private function tell(NotifyUnread|NotifyMentions $unread): void
    {
        $message = $this->conversations->message($unread->conversationId, $unread->messageId);
        if (null === $message || $message->isDeleted() || null === $message->authorId) {
            return;
        }
        $mention = $unread instanceof NotifyMentions;
        $untold = $mention
            ? $this->conversations->takeMentioned($unread->conversationId, $message->position, array_values(array_diff(ReferenceTokens::members($message->body), [$message->authorId])))
            : $this->conversations->takeUntold($unread->conversationId, $message->position);
        if ([] === $untold) {
            return;
        }
        $author = $this->conversations->persons([$message->authorId])[$message->authorId] ?? null;
        $conversation = $this->conversations->find($untold[0], $unread->conversationId);
        if (null === $author || null === $conversation) {
            return;
        }
        $byLocale = [];
        foreach ($this->users->members($this->workspace->id()) as $member) {
            if (\in_array($member->userId, $untold, true) && $this->access->takesPart($member->email)) {
                $byLocale[$member->locale ?? $unread->locale][] = $member->email;
            }
        }
        $link = $this->urls->generate('messaging_show', ['id' => $conversation->id]);
        foreach ($byLocale as $locale => $emails) {
            $this->notifier->notify($emails, new NotificationMessage(
                $conversation->isGroup()
                    ? $this->translator->trans($mention ? 'messaging.notify.mention_group' : 'messaging.notify.group', ['%name%' => $author->name, '%group%' => $conversation->name], null, $locale)
                    : $this->translator->trans($mention ? 'messaging.notify.mention_direct' : 'messaging.notify.direct', ['%name%' => $author->name], null, $locale),
                null,
                $link,
                $this->translator->trans('messaging.title', [], null, $locale),
            ));
        }
    }
}
