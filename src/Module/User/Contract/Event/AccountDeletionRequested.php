<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Event;

use App\Shared\Message\Message;

/**
 * An account is about to be deleted (docs/access.md, "Deleting your account"): a module that would
 * be left without someone it needs refuses here, with the reason the account reads (the only super
 * admin of a workspace, the only system admin). Nothing is deleted yet.
 */
final class AccountDeletionRequested
{
    /** @var list<Message> */
    private array $refusals = [];

    public function __construct(
        public readonly string $email,
        public readonly string $userId,
    ) {
    }

    /**
     * The reason, as the account reads it, in its language (translations/errors.<locale>.yaml).
     */
    public function refuse(Message $reason): void
    {
        $this->refusals[] = $reason;
    }

    /**
     * @return list<Message>
     */
    public function refusals(): array
    {
        return $this->refusals;
    }
}
