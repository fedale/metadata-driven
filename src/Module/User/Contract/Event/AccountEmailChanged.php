<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Event;

/**
 * An account's email changed, the new address proved by the link mailed to it. Each module that
 * keeps something of the account by its email (the RBAC assignments of every workspace, the
 * personal tokens, the grants, the notifications) moves it to the new one, in the same
 * transaction: left behind, it would be lost to the member, and given to whoever signs up with
 * the old address later.
 */
final readonly class AccountEmailChanged
{
    public function __construct(
        public string $email,
        public string $newEmail,
        public string $userId,
    ) {
    }
}
