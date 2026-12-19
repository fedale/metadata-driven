<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Dto;

/**
 * An account an admin creates (UserManagerInterface::createAccount()): its password is never its
 * own, so the account must choose one, from the welcome link or at its first sign-in.
 */
final readonly class NewAccount
{
    public function __construct(
        public string $email,
        public ?string $firstName = null,
        public ?string $lastName = null,
        /**
         * The password the admin typed or generated, changed at the first sign-in; null: a welcome
         * link instead, the account holding an unusable password until it is used.
         */
        #[\SensitiveParameter]
        public ?string $password = null,
        /**
         * The workspaces it becomes a member of (ids); none is allowed.
         *
         * @var list<string>
         */
        public array $workspaceIds = [],
    ) {
    }

    public function sendsLink(): bool
    {
        return null === $this->password;
    }
}
