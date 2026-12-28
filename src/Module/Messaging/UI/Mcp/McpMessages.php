<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Mcp;

use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Application\MessagingAccess;
use App\Module\Messaging\Domain\Exception\ConversationNotFound;
use App\Module\Messaging\Domain\Exception\MessagingRefused;
use App\Shared\Mcp\McpCallers;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Message\MessageTranslator;

/**
 * What the tools of the messages share (docs/mcp.md, "Messages"): who may call them, and the members and
 * groups they name.
 */
final readonly class McpMessages
{
    public function __construct(
        private McpCallers $callers,
        private MessagingAccess $access,
        private Conversations $conversations,
        private MessageTranslator $messages,
    ) {
    }

    /**
     * @throws McpToolFailed
     */
    public function mayRead(): void
    {
        $this->check(true === $this->callers->current()?->readsMessages);
    }

    /**
     * @throws McpToolFailed
     */
    public function mayWrite(): void
    {
        $caller = $this->callers->current();
        if (true === $caller?->readsMessages && !$caller->writesMessages) {
            throw new McpToolFailed('This connection may only read the messages: its token or application was not given writing them.');
        }
        $this->check(true === $caller?->writesMessages);
    }

    /**
     * Names alone, which reading or writing both need.
     *
     * @throws McpToolFailed
     */
    public function mayList(): void
    {
        $caller = $this->callers->current();
        $this->check(true === $caller?->readsMessages || true === $caller?->writesMessages);
    }

    /**
     * Whom one may write to, as they are called: a name, with the email of those who share it.
     *
     * @return array<string, string> id => name
     */
    public function members(): array
    {
        return MessagingAccess::names($this->access->others());
    }

    /**
     * @param array<mixed> $named names, as members() gives them, or ids
     *
     * @return list<string> their ids
     *
     * @throws McpToolFailed
     */
    public function memberIds(array $named): array
    {
        $members = $this->members();

        return array_values(array_map(fn (mixed $name): string => $this->idOf(\is_string($name) ? $name : '', $members, 'member you may write to'), $named));
    }

    /**
     * @param string $named the id of a conversation, or a group's name
     *
     * @return string its id: whether it is theirs is checked by Conversations
     *
     * @throws McpToolFailed
     */
    public function conversationId(string $named): string
    {
        return 1 === preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $named) ? strtolower($named) : $this->idOf($named, $this->conversations->groups(), 'group of yours');
    }

    /**
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     *
     * @throws McpToolFailed
     */
    public function run(callable $do): mixed
    {
        try {
            return $do();
        } catch (ConversationNotFound) {
            throw new McpToolFailed('No such conversation of yours.');
        } catch (MessagingRefused $e) {
            throw new McpToolFailed($this->messages->trans($e->reason));
        }
    }

    /**
     * @param array<string, string> $names id => name
     */
    private function idOf(string $named, array $names, string $what): string
    {
        if (isset($names[strtolower($named)])) {
            return strtolower($named);
        }
        $same = array_keys(array_filter($names, static fn (string $name): bool => mb_strtolower($name) === mb_strtolower(trim($named))));

        return match (\count($same)) {
            1 => $same[0],
            0 => throw new McpToolFailed(\sprintf('"%s" is no %s: list_message_recipients gives them.', $named, $what)),
            default => throw new McpToolFailed(\sprintf('"%s" is the name of several: give the id of one, %s.', $named, implode(', ', $same))),
        };
    }

    private function check(bool $given): void
    {
        if (!$given) {
            throw new McpToolFailed('This connection was not given the messages: a personal token made with "Messages too", or an application allowed the messages, opens them. A key has none.');
        }
        if (!$this->access->available()) {
            throw new McpToolFailed('You may not use the messages: it takes the permission messages.use.');
        }
    }
}
