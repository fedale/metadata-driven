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
 *
 * Its sign-up (PortalSignups) is open while it has a sign-up form: one of the workspace's forms,
 * rooted at the object, which strangers fill to become one of its records. The sign-up role is
 * given to whoever signs up; the domains, if any, are the only ones whose addresses may.
 */
final readonly class PortalObject
{
    /**
     * @param list<string> $loginFields
     * @param list<string> $signupDomains lowercase, with no "@"
     */
    public function __construct(
        public string $object,
        public ?string $emailField,
        public \DateTimeImmutable $createdAt,
        public array $loginFields = [],
        public ?string $defaultRole = null,
        public ?string $signupForm = null,
        public ?string $signupRole = null,
        public array $signupDomains = [],
    ) {
    }

    /** Whether strangers may sign up to the portal (/portal/<object>/register). */
    public function isSignupOpen(): bool
    {
        return null !== $this->signupForm;
    }

    /**
     * Whether an address may sign up: any, with no domain listed; else one whose domain is listed,
     * exactly (a listed "acme.com" takes "mario@acme.com", not "mario@mail.acme.com").
     */
    public function allowsSignupOf(string $email): bool
    {
        if ([] === $this->signupDomains) {
            return true;
        }
        $at = strrpos($email, '@');

        return false !== $at && \in_array(mb_strtolower(substr($email, $at + 1)), $this->signupDomains, true);
    }

    /**
     * The same portal object with other sign-up settings.
     *
     * @param list<string> $domains lowercase, with no "@"
     */
    public function withSignup(?string $form, ?string $role, array $domains): self
    {
        return new self($this->object, $this->emailField, $this->createdAt, $this->loginFields, $this->defaultRole, $form, $role, $domains);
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
