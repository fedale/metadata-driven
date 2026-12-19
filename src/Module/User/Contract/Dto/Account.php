<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Dto;

/**
 * An account of the installation, as the console lists them (UserManagerInterface::accounts()).
 */
final readonly class Account
{
    public function __construct(
        public string $id,
        /** As stored. */
        public string $email,
        /** The profile's full name, or the email. */
        public string $displayName,
        public bool $active,
        public bool $systemAdmin,
        /** Its password is not its own yet: an admin created it (a welcome link or a password given). */
        public bool $passwordChangeRequired,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $lastLoginAt,
        /**
         * The ids of the workspaces it is a member of, the oldest membership first.
         *
         * @var list<string>
         */
        public array $workspaceIds,
    ) {
    }
}
