<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Event;

/**
 * An account was created: by a system admin on the console, by a workspace's admin, from the
 * command line, or by someone accepting an invitation with an address that had none. Raised
 * once per account, whatever the workspaces it joined (none, maybe): each of those raises its
 * own MemberAdded.
 */
final readonly class UserCreated
{
    /** The person chose the password (an invitation accepted, the first administrator). */
    public const string PASSWORD_OWN = 'own';

    /** No password yet: a welcome link lets the person choose one. */
    public const string PASSWORD_WELCOME_LINK = 'welcome_link';

    /** A password given by whoever made the account, changed at the first sign-in. */
    public const string PASSWORD_TO_CHANGE = 'to_change';

    /**
     * @param list<string> $workspaceIds the workspaces it joined as it was created
     * @param string       $password     one of the PASSWORD_* constants
     */
    public function __construct(
        public string $email,
        public ?string $firstName,
        public ?string $lastName,
        public array $workspaceIds,
        public string $password,
    ) {
    }
}
