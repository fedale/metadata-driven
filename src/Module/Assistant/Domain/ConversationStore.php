<?php

declare(strict_types=1);

namespace App\Module\Assistant\Domain;

/**
 * The conversations of the current workspace (core.assistant_conversation).
 */
interface ConversationStore
{
    /**
     * @return list<ConversationSummary> the owner's, the latest first
     */
    public function owned(string $owner): array;

    public function find(string $owner, string $id): ?Conversation;

    public function save(Conversation $conversation): void;

    public function delete(string $owner, string $id): bool;

    /**
     * Deletes the owner's conversations but the $keep latest.
     */
    public function keepLatest(string $owner, int $keep): void;

    /** Deletes every conversation of the owner. */
    public function forget(string $owner): void;
}
