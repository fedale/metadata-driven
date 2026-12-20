<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

use App\Module\Assistant\Domain\Conversation;
use App\Module\Assistant\Domain\ConversationStore;
use App\Module\Assistant\Domain\ConversationSummary;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A member's conversations: made, listed, found, deleted; the latest kept only
 * (app.assistant.conversations_per_member); one request at a time on each (a lock).
 */
final readonly class Conversations
{
    /** The longest message a member sends, in characters. */
    public const int MAX_TEXT = 20_000;

    public function __construct(
        private ConversationStore $store,
        private LockFactory $locks,
        #[Autowire('%app.assistant.conversations_per_member%')]
        private int $kept,
    ) {
    }

    /**
     * @return list<ConversationSummary>
     */
    public function owned(string $owner): array
    {
        return $this->store->owned($owner);
    }

    public function find(string $owner, string $id): ?Conversation
    {
        return Uuid::isValid($id) ? $this->store->find($owner, $id) : null;
    }

    /**
     * A new conversation, titled after its first message; the oldest beyond the kept ones go.
     */
    public function start(string $owner, string $text): Conversation
    {
        $now = new \DateTimeImmutable();
        $title = trim((string) preg_replace('/\s+/u', ' ', $text));
        $conversation = new Conversation(Uuid::v7()->toRfc4122(), $owner, mb_strlen($title) > 80 ? mb_substr($title, 0, 79).'…' : $title, [], null, $now, $now);
        $this->store->save($conversation);
        $this->store->keepLatest($owner, $this->kept);

        return $conversation;
    }

    public function delete(string $owner, string $id): bool
    {
        return Uuid::isValid($id) && $this->store->delete($owner, $id);
    }

    public function forget(string $owner): void
    {
        $this->store->forget($owner);
    }

    /**
     * The conversation's lock, taken: null while another request answers in it.
     */
    public function lock(Conversation $conversation): ?SharedLockInterface
    {
        // Released when the request ends, or after ten minutes if it died without releasing it.
        $lock = $this->locks->createLock('assistant-conversation-'.$conversation->id, 600);

        return $lock->acquire() ? $lock : null;
    }
}
