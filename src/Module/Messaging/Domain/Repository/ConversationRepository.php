<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Repository;

use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Model\Conversation;
use App\Module\Messaging\Domain\Model\ConversationSummary;
use App\Module\Messaging\Domain\Model\Person;

/**
 * The current workspace's conversations. A conversation is read as one of its participants only:
 * find() and lock() give none to anyone else, and what takes a conversation's id alone is called
 * with one they gave.
 */
interface ConversationRepository
{
    /**
     * @return list<ConversationSummary> the latest first
     */
    public function ofMember(string $userId, int $limit): array;

    /**
     * @return array<string, string> the groups they are in, id => name, the latest first
     */
    public function groupsOf(string $userId): array;

    public function find(string $userId, string $id): ?Conversation;

    /** The id of the conversation a message is in, when it is one of the member's. */
    public function conversationOf(string $userId, string $messageId): ?string;

    /**
     * find(), the conversation kept from changing until the end of the transaction: the positions
     * and the revisions are given one at a time.
     */
    public function lock(string $userId, string $id): ?Conversation;

    /**
     * The conversation between two members, made if there is none: one for both, even when each
     * opens it at the same moment.
     */
    public function direct(string $userId, string $otherId): string;

    /**
     * @param list<string> $userIds the participants, who makes it first
     */
    public function addGroup(string $name, array $userIds): string;

    public function rename(string $id, string $name): void;

    /**
     * The participants, from the longest standing.
     *
     * @return list<Person>
     */
    public function people(string $id): array;

    /**
     * @param list<string> $userIds
     *
     * @return array<string, Person> by user id, those whose account is there
     */
    public function persons(array $userIds): array;

    /**
     * @param list<string> $userIds already in: left as they are
     */
    public function join(string $id, array $userIds, int $lastReadPosition): void;

    /**
     * Takes a participant away, and the conversation with the last one.
     */
    public function leave(string $id, string $userId): void;

    public function addMessage(ChatMessage $message): void;

    /**
     * The new text of a message, or its deletion, its reactions with it. The replies to it take its revision too: they
     * quote it.
     */
    public function changeMessage(ChatMessage $message): void;

    public function message(string $conversationId, string $id): ?ChatMessage;

    /**
     * @param list<string> $ids
     *
     * @return array<string, ChatMessage> by id
     */
    public function messagesById(string $conversationId, array $ids): array;

    /**
     * @return list<ChatMessage> the oldest first, both ends included
     */
    public function messages(string $conversationId, int $from, int $to): array;

    /**
     * Those sent or changed since a revision: all of them, by position; or, given a limit, the first
     * ones by revision, as many as it says and those of the last one's revision.
     *
     * @return list<ChatMessage>
     */
    public function changedSince(string $conversationId, int $revision, ?int $limit = null): array;

    /**
     * Adds a member's reaction to a message, or takes it back.
     *
     * @return bool false: it was so already
     */
    public function react(string $messageId, string $userId, string $emoji, bool $on): bool;

    /** Something of a message changed but its text: it and its conversation take the revision. */
    public function touch(ChatMessage $message, int $revision): void;

    /**
     * @param list<string> $messageIds
     *
     * @return array<string, array<string, list<string>>> message id => emoji => user ids, from the first
     */
    public function reactions(array $messageIds): array;

    /** Read up to a position; never back. */
    public function markRead(string $conversationId, string $userId, int $position): void;

    /** The messages not read yet, in every conversation of a member. */
    public function unreadCount(string $userId): int;

    /**
     * The participants to tell of a message: who has not read up to it, and was told of nothing
     * since they last read. They count as told from here on.
     *
     * @return list<string> user ids
     */
    public function takeUntold(string $conversationId, int $position): array;

    /**
     * Those of the members mentioned in a message to tell of it: the participants who have not
     * read up to it, nor were told of it or of a later one; told of an earlier one, they are told
     * again. They count as told from here on.
     *
     * @param list<string> $userIds
     *
     * @return list<string> user ids
     */
    public function takeMentioned(string $conversationId, int $position, array $userIds): array;

    /**
     * Before an account goes: the conversations it is alone in, in every workspace the session sees.
     */
    public function deleteAloneIn(string $userId): void;
}
