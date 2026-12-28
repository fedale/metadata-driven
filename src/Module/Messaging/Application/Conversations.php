<?php

declare(strict_types=1);

namespace App\Module\Messaging\Application;

use App\Module\Messaging\Application\Message\NotifyMentions;
use App\Module\Messaging\Application\Message\NotifyUnread;
use App\Module\Messaging\Contract\WorkflowMessagesInterface;
use App\Module\Messaging\Domain\Exception\ConversationNotFound;
use App\Module\Messaging\Domain\Exception\MessagingRefused;
use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Model\Conversation;
use App\Module\Messaging\Domain\Model\ConversationSummary;
use App\Module\Messaging\Domain\Model\Emoji;
use App\Module\Messaging\Domain\Model\Person;
use App\Module\Messaging\Domain\Model\ReferenceTokens;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\Realtime\Contract\RealtimeInterface;
use App\Module\Realtime\Contract\RealtimeSignal;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use App\Shared\Workspace\CurrentWorkspace;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The conversations of who is signed in (docs/messages.md). The one place where "a participant
 * only" is checked: every method reads the conversation as theirs, and someone else's, an admin's
 * included, is not found.
 */
final readonly class Conversations
{
    public const int MAX_TEXT = WorkflowMessagesInterface::MAX_TEXT;
    public const int MAX_NAME = 100;
    /** The most participants of a group. */
    public const int MAX_PEOPLE = 50;
    /** What a message may name with "@": each is looked up for whoever reads it. */
    public const int MAX_REFERENCES = 30;
    /** The conversations of the list. */
    private const int LISTED = 100;
    /** What is left unread this long is told by the bell. */
    private const int NOTIFY_AFTER_MS = 5 * 60_000;

    public function __construct(
        private ConversationRepository $repository,
        private MessagingAccess $access,
        private TransactionRunner $transactions,
        private CurrentWorkspace $workspace,
        private MessageBusInterface $bus,
        // config/packages/rate_limiter.yaml
        private RateLimiterFactoryInterface $messageSendLimiter,
        private RateLimiterFactoryInterface $messageReactLimiter,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private RealtimeInterface $realtime,
    ) {
    }

    /**
     * @return list<ConversationSummary> the latest first
     */
    public function all(): array
    {
        return $this->repository->ofMember($this->access->me(), self::LISTED);
    }

    public function unreadCount(): int
    {
        return $this->repository->unreadCount($this->access->me());
    }

    /**
     * @throws ConversationNotFound
     */
    public function get(string $id): Conversation
    {
        return $this->repository->find($this->access->me(), $id) ?? throw new ConversationNotFound();
    }

    /**
     * The id of the conversation a message is in, one of theirs.
     *
     * @throws ConversationNotFound
     */
    public function of(string $messageId): string
    {
        return $this->repository->conversationOf($this->access->me(), $messageId) ?? throw new ConversationNotFound();
    }

    /**
     * @return list<Person> the participants, from the longest standing
     */
    public function people(Conversation $conversation): array
    {
        return $this->repository->people($conversation->id);
    }

    /**
     * Who renames a group and takes others out of it: who made it, or, once they are gone, the
     * participant of longest standing who may still sign in. Null for a direct conversation.
     *
     * @param list<Person> $people the conversation's
     */
    public function manager(Conversation $conversation, array $people): ?Person
    {
        return $conversation->isGroup() ? array_find($people, static fn (Person $person): bool => $person->active) : null;
    }

    /**
     * Whether someone else is there to read.
     *
     * @param list<Person> $people the conversation's
     */
    public function hasReaders(array $people): bool
    {
        return [] !== $this->readers($people);
    }

    /**
     * The others who may read: members, holding messages.use.
     *
     * @param list<Person> $people the conversation's
     *
     * @return list<Person>
     */
    public function readers(array $people): array
    {
        $me = $this->access->me();

        return array_values(array_filter($people, fn (Person $person): bool => $me !== $person->userId && $person->active && $this->access->takesPart($person->email)));
    }

    /**
     * @return array<string, string> the groups they are in, id => name, the latest first
     */
    public function groups(): array
    {
        return $this->repository->groupsOf($this->access->me());
    }

    /**
     * Whether a text could be sent, to a conversation there may not be yet.
     *
     * @param list<Person>|list<string> $people its participants, or their ids
     *
     * @throws MessagingRefused
     */
    public function check(string $text, array $people): void
    {
        self::checkReferences(self::body($text), array_map(static fn (Person|string $person): string => $person instanceof Person ? $person->userId : $person, $people));
    }

    /**
     * Writes the first message to other members: one, with no name, in the conversation held with
     * them already, if any; or a new group.
     *
     * @param list<string> $userIds
     * @param string|null  $workflow the name of the workflow writing in their name: its runs have
     *                               limits of their own, and take none of theirs
     *
     * @return string the conversation's id
     *
     * @throws MessagingRefused
     */
    public function start(array $userIds, ?string $name, string $text, ?string $workflow = null): string
    {
        $me = $this->access->me();
        $others = $this->others($userIds);
        $text = self::body($text);
        $name = trim($name ?? '');
        if ('' === $name && \count($others) > 1) {
            throw new MessagingRefused(new Message('messaging.name_needed', 'A conversation of several members needs a name.'));
        }
        $name = '' === $name ? null : self::name($name);
        if (\count($others) >= self::MAX_PEOPLE) {
            throw self::tooMany();
        }
        if (null === $workflow) {
            $this->throttle($me);
        }

        $id = $this->transactions->run(function () use ($me, $others, $name, $text, $workflow): string {
            $id = null === $name ? $this->repository->direct($me, $others[0]) : $this->repository->addGroup($name, [$me, ...$others]);
            $this->write($me, $this->lock($me, $id), $text, null, $workflow);

            return $id;
        });
        $this->signal($id);

        return $id;
    }

    /**
     * @param string|null $workflow as for start()
     *
     * @throws ConversationNotFound
     * @throws MessagingRefused
     */
    public function send(string $id, string $text, ?string $replyTo = null, ?string $workflow = null): ChatMessage
    {
        $me = $this->access->me();
        $people = $this->people($this->get($id));
        $text = self::body($text);
        if (!$this->hasReaders($people)) {
            throw self::noReaders();
        }
        if (null === $workflow) {
            $this->throttle($me);
        }

        $message = $this->transactions->run(function () use ($me, $id, $text, $replyTo, $workflow): ChatMessage {
            $conversation = $this->lock($me, $id);
            $quoted = null === $replyTo || '' === $replyTo ? null : $this->repository->message($id, $replyTo);

            // One deleted, or of another conversation, meanwhile: the message goes as no reply.
            return $this->write($me, $conversation, $text, null === $quoted || $quoted->isDeleted() ? null : $quoted->id, $workflow);
        });
        $this->signal($id);

        return $message;
    }

    /**
     * Changes a message of one's own.
     *
     * @throws ConversationNotFound
     * @throws MessagingRefused
     */
    public function edit(string $id, string $messageId, string $text): ChatMessage
    {
        $text = self::body($text);

        return $this->change($id, $messageId, function (ChatMessage $message, int $revision, Conversation $conversation) use ($text): ChatMessage {
            if ($text === $message->body) {
                return $message;
            }
            self::checkReferences($text, $this->ids($conversation), $message->body);
            $edited = new ChatMessage(
                $message->id, $message->conversationId, $message->authorId, $message->position, $revision, $message->replyToId, $text, $message->createdAt, new \DateTimeImmutable(), null, $message->workflow,
            );
            $this->notifyMentioned($edited);

            return $edited;
        });
    }

    /**
     * Deletes a message of one's own: its text goes, its place stays.
     *
     * @throws ConversationNotFound
     */
    public function delete(string $id, string $messageId): ChatMessage
    {
        return $this->change($id, $messageId, static fn (ChatMessage $message, int $revision): ChatMessage => new ChatMessage(
            $message->id, $message->conversationId, $message->authorId, $message->position, $revision, $message->replyToId, '', $message->createdAt, $message->editedAt, new \DateTimeImmutable(), $message->workflow,
        ));
    }

    /**
     * Reacts to a message, or takes one's reaction back. Nobody is told: it is no message.
     *
     * @throws ConversationNotFound
     * @throws MessagingRefused
     */
    public function react(string $id, string $messageId, string $emoji, bool $on): ChatMessage
    {
        $me = $this->access->me();
        $this->get($id);
        if (!Emoji::isOffered($emoji)) {
            throw new MessagingRefused(new Message('messaging.emoji_unknown', 'Choose an emoji of the list.'));
        }
        if (!$this->messageReactLimiter->create($me)->consume()->isAccepted()) {
            throw new MessagingRefused(new Message('messaging.reactions_too_fast', 'Too many reactions in a minute: wait a moment.'), true);
        }

        $message = $this->transactions->run(function () use ($me, $id, $messageId, $emoji, $on): ChatMessage {
            $conversation = $this->lock($me, $id);
            $message = $this->message($conversation, $messageId) ?? throw new ConversationNotFound();
            if ($this->repository->react($message->id, $me, $emoji, $on)) {
                $this->repository->touch($message, $conversation->revision + 1);
            }

            return $message;
        });
        $this->signal($id);

        return $message;
    }

    /**
     * A message of one's own, to change.
     *
     * @throws ConversationNotFound
     */
    public function mine(string $id, string $messageId): ChatMessage
    {
        $message = $this->repository->message($this->get($id)->id, $messageId);
        if (null === $message || $message->isDeleted() || $message->authorId !== $this->access->me()) {
            throw new ConversationNotFound();
        }

        return $message;
    }

    /**
     * A message to answer, or to react to; null when it is not there, or deleted.
     */
    public function message(Conversation $conversation, string $messageId): ?ChatMessage
    {
        $message = $this->repository->message($conversation->id, $messageId);

        return true === $message?->isDeleted() ? null : $message;
    }

    /**
     * @param int|null $position of the last message read; null: them all
     */
    public function read(Conversation $conversation, ?int $position = null): void
    {
        $this->repository->markRead($conversation->id, $this->access->me(), min($position ?? $conversation->lastPosition, $conversation->lastPosition));
    }

    /**
     * @param list<string> $userIds
     *
     * @throws ConversationNotFound
     * @throws MessagingRefused
     */
    public function add(string $id, array $userIds): void
    {
        $me = $this->access->me();
        $this->group($id);
        $others = $this->others($userIds);
        $this->transactions->run(function () use ($me, $id, $others): void {
            $conversation = $this->lock($me, $id);
            $in = array_map(static fn (Person $person): string => $person->userId, $this->people($conversation));
            $new = array_values(array_diff($others, $in));
            if (\count($in) + \count($new) > self::MAX_PEOPLE) {
                throw self::tooMany();
            }
            // The last message unread: the group shows as new to them, and the bell tells them of it.
            $this->repository->join($id, $new, max(0, $conversation->lastPosition - 1));
            $last = $this->repository->messages($id, $conversation->lastPosition, $conversation->lastPosition)[0] ?? null;
            if (null !== $last && [] !== $new) {
                $this->notifyLater($last);
            }
        });
        $this->signal($id);
    }

    /**
     * @throws ConversationNotFound also when one does not manage the group
     */
    public function remove(string $id, string $userId): void
    {
        $this->managed($id);
        if ($userId === $this->access->me()) {
            throw new ConversationNotFound();
        }
        $this->repository->leave($id, $userId);
        $this->signal($id, $userId);
    }

    /**
     * @throws ConversationNotFound
     */
    public function leave(string $id): void
    {
        $this->group($id);
        $this->repository->leave($id, $this->access->me());
        $this->signal($id, $this->access->me());
    }

    /**
     * @throws ConversationNotFound also when one does not manage the group
     * @throws MessagingRefused
     */
    public function rename(string $id, string $name): void
    {
        $this->managed($id);
        $this->repository->rename($id, self::name(trim($name)));
        $this->signal($id);
    }

    /**
     * Tells the open pages of the participants, and of who was one until now: which conversation
     * and how far it goes, nothing of what is in it.
     */
    private function signal(string $id, ?string $gone = null): void
    {
        if (!$this->realtime->isAvailable()) {
            return;
        }
        $userIds = array_map(static fn (Person $person): string => $person->userId, $this->repository->people($id));
        if (null !== $gone) {
            $userIds[] = $gone;
        }
        $this->realtime->signal($userIds, RealtimeSignal::Conversation, ['id' => $id, 'revision' => $this->repository->find($this->access->me(), $id)->revision ?? 0]);
    }

    private function group(string $id): Conversation
    {
        $conversation = $this->get($id);

        return $conversation->isGroup() ? $conversation : throw new ConversationNotFound();
    }

    private function managed(string $id): void
    {
        $conversation = $this->group($id);
        if ($this->manager($conversation, $this->people($conversation))?->userId !== $this->access->me()) {
            throw new ConversationNotFound();
        }
    }

    private function lock(string $me, string $id): Conversation
    {
        return $this->repository->lock($me, $id) ?? throw new ConversationNotFound();
    }

    /** In a transaction, the conversation locked. */
    private function write(string $me, Conversation $conversation, string $text, ?string $replyTo, ?string $workflow): ChatMessage
    {
        self::checkReferences($text, $this->ids($conversation));
        $message = new ChatMessage(Uuid::v7()->toRfc4122(), $conversation->id, $me, $conversation->lastPosition + 1, $conversation->revision + 1, $replyTo, $text, new \DateTimeImmutable(), workflow: $workflow);
        $this->repository->addMessage($message);
        // Who writes has read what was there.
        $this->repository->markRead($conversation->id, $me, $message->position);
        $this->notifyLater($message);
        $this->notifyMentioned($message);

        return $message;
    }

    /**
     * @param \Closure(ChatMessage, int, Conversation): ChatMessage $change given the message, the revision of the change and the conversation
     */
    private function change(string $id, string $messageId, \Closure $change): ChatMessage
    {
        $me = $this->access->me();

        $message = $this->transactions->run(function () use ($me, $id, $messageId, $change): ChatMessage {
            $conversation = $this->lock($me, $id);
            $message = $this->mine($id, $messageId);
            $changed = $change($message, $conversation->revision + 1, $conversation);
            if ($changed !== $message) {
                $this->repository->changeMessage($changed);
            }

            return $changed;
        });
        $this->signal($id);

        return $message;
    }

    /**
     * Only who is in the conversation is mentioned: nobody else's name is shown there, nor are they
     * told. What else a message names is checked for each reader (References), not here.
     *
     * @param list<string> $participants their ids
     * @param string       $before       the text it replaces: who it mentions may have left since
     */
    private static function checkReferences(string $text, array $participants, string $before = ''): void
    {
        if (array_sum(array_map(\count(...), ReferenceTokens::in($text))) > self::MAX_REFERENCES) {
            throw new MessagingRefused(new Message('messaging.too_many_references', 'A message names %max% things at most.', ['max' => self::MAX_REFERENCES]));
        }
        $new = array_diff(ReferenceTokens::members($text), ReferenceTokens::members($before));
        if ([] !== array_diff($new, $participants)) {
            throw new MessagingRefused(new Message('messaging.mention_unknown', 'Only who is in the conversation can be mentioned.'));
        }
    }

    /**
     * @return list<string> the participants'
     */
    private function ids(Conversation $conversation): array
    {
        return array_map(static fn (Person $person): string => $person->userId, $this->people($conversation));
    }

    private function notifyLater(ChatMessage $message): void
    {
        $this->notify(new NotifyUnread($this->workspace->id(), $message->conversationId, $message->id, $this->translator->getLocale()), [new DelayStamp(self::NOTIFY_AFTER_MS)]);
    }

    /** At once: those told of the message already, or who have read it, are not told again. */
    private function notifyMentioned(ChatMessage $message): void
    {
        if ([] !== array_diff(ReferenceTokens::members($message->body), [$message->authorId])) {
            $this->notify(new NotifyMentions($this->workspace->id(), $message->conversationId, $message->id, $this->translator->getLocale()));
        }
    }

    /**
     * @param list<StampInterface> $stamps
     */
    private function notify(NotifyUnread|NotifyMentions $notice, array $stamps = []): void
    {
        $this->transactions->whenDone(function (bool $committed) use ($notice, $stamps): void {
            if (!$committed) {
                return;
            }
            try {
                $this->bus->dispatch($notice, $stamps);
            } catch (\Throwable $e) {
                // The message is sent, and counted by the icon: a queue down is no reason to say it is not.
                $this->logger->error('The members were not told of the message {id}: {reason}', ['id' => $notice->messageId, 'reason' => $e->getMessage(), 'exception' => $e]);
            }
        });
    }

    /**
     * @param list<string> $userIds
     *
     * @return non-empty-list<string> those one may write to
     */
    private function others(array $userIds): array
    {
        $others = array_values(array_intersect(array_unique($userIds), array_keys($this->access->others())));

        return [] === $others ? throw new MessagingRefused(new Message('messaging.nobody', 'Choose who to write to.')) : $others;
    }

    private function throttle(string $me): void
    {
        if (!$this->messageSendLimiter->create($me)->consume()->isAccepted()) {
            throw new MessagingRefused(new Message('messaging.too_fast', 'Too many messages in a minute: wait a moment, then send it again.'), true);
        }
    }

    public static function noReaders(): MessagingRefused
    {
        return new MessagingRefused(new Message('messaging.no_readers', 'Nobody else is here to read you any more.'));
    }

    private static function tooMany(): MessagingRefused
    {
        return new MessagingRefused(new Message('messaging.too_many_people', 'A group has %max% members at most.', ['max' => self::MAX_PEOPLE]));
    }

    private static function name(string $name): string
    {
        if ('' === $name || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > self::MAX_NAME) {
            throw new MessagingRefused(new Message('messaging.name_length', 'A name has 1 to %max% characters.', ['max' => self::MAX_NAME]));
        }

        return str_replace("\0", '', $name);
    }

    private static function body(string $text): string
    {
        // PostgreSQL takes no NUL in a text.
        $text = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text));
        if ('' === $text || !mb_check_encoding($text, 'UTF-8')) {
            throw new MessagingRefused(new Message('messaging.empty', 'Write a message first.'));
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            throw new MessagingRefused(new Message('messaging.too_long', 'A message has %max% characters at most.', ['max' => self::MAX_TEXT]));
        }

        return $text;
    }
}
