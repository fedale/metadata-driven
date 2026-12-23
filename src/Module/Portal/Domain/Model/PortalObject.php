<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Model;

/**
 * An object whose records may sign in to the workspace's portal: each record is a person, given
 * an identity of its own (PortalIdentity). Each portal object is a portal of its own
 * (/portal/<object>/…): its identities sign in there only, and an email is unique within it.
 *
 * Its email field is where an identity takes its address from, and is kept in step with; null
 * once that field was purged, until another is chosen. Its login fields are what its people sign
 * in with (signInFields()): unique fields of the object, in order; none chosen, the email field.
 * Its default role, a portal role, is given to each identity as access is given (PortalAccess).
 */
final readonly class PortalObject
{
    /**
     * @param list<string> $loginFields
     */
    public function __construct(
        public string $object,
        public ?string $emailField,
        public \DateTimeImmutable $createdAt,
        public array $loginFields = [],
        public ?string $defaultRole = null,
    ) {
    }

    /**
     * The fields a sign-in looks the value typed up in, in order: the login fields chosen, else
     * the email field (none when it was purged and no login field is left).
     *
     * @return list<string>
     */
    public function signInFields(): array
    {
        if ([] !== $this->loginFields) {
            return $this->loginFields;
        }

        return null === $this->emailField ? [] : [$this->emailField];
    }
}
