<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Event;

/**
 * An account is about to be deleted (docs/access.md, "Deleting your account"): a module that would
 * be left without someone it needs refuses here, with the reason the account reads (the only super
 * admin of a workspace, the only system admin). Nothing is deleted yet.
 */
final class AccountDeletionRequested
{
    /** @var list<string> */
    private array $refusals = [];

    public function __construct(
        public readonly string $email,
        public readonly string $userId,
    ) {
    }

    public function refuse(string $reason): void
    {
        $this->refusals[] = $reason;
    }

    /**
     * @return list<string>
     */
    public function refusals(): array
    {
        return $this->refusals;
    }
}
