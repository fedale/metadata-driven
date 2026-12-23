<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Dto\FileListSettings;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormNodeDto;
use App\Module\Metadata\Contract\Dto\ManyToManySettings;
use App\Module\Metadata\Contract\Dto\RelationSettings;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Model\PortalObject;
use App\Module\Portal\Domain\Model\PortalSignup;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Portal\Domain\Repository\PortalObjectRepository;
use App\Module\Portal\Domain\Repository\PortalSignupRepository;
use App\Module\Record\Contract\Exception\FormValidationFailed;
use App\Module\Record\Contract\FormRecordManagerInterface;
use App\Module\Record\Contract\FormSheetsInterface;
use App\Module\Record\Contract\RecordUniqueValuesInterface;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * A portal object's sign-up (docs/portal.md#signing-up): strangers fill its sign-up form, one of
 * the workspace's forms, and become one of its records with an identity once they followed the
 * link mailed to the address they gave, choosing their password there.
 *
 * - **Nothing is made before the address is confirmed**: the form's data waits in portal_signup
 *   (PortalSignup), and is saved by confirm(), the record with its sections and the identity in
 *   one transaction. An address never confirmed leaves no record, runs no workflow (the record's
 *   "created" workflows run on confirmation) and takes no unique value.
 * - **The form is saved as the system**, no one being signed in: the record permissions are not
 *   checked, the form being what the workspace lets strangers fill. So the form may only hold
 *   fields a stranger can fill alone (no relation, no many-to-many, no file: assertForm()), and
 *   only a member who could create its records themselves opens the sign-up with it.
 * - **The answer is the same whether the address is taken or not**: a taken one (an identity of
 *   the portal has it, or a record holds it in a unique email field) gets a mail saying so instead
 *   of a link, and the page says "check your inbox" all the same, after the same checks.
 * - **The password is chosen by whoever holds the mailbox**, on the confirmation's page: no one
 *   signing up with someone else's address chooses the password of the account its owner opens.
 */
final class PortalSignups
{
    /**
     * The field types refused in a sign-up form: those a stranger can't fill on their own (a
     * relation, a many-to-many, a file), and a password, which would wait in clear in the
     * sign-up's data until confirmed (the record hashes it only when it is saved).
     */
    private const array UNFIT_TYPES = [RelationSettings::FIELD_TYPE, ManyToManySettings::FIELD_TYPE, FileListSettings::FIELD_TYPE, 'password'];

    public function __construct(
        private readonly PortalObjectRepository $objects,
        private readonly PortalSignupRepository $signups,
        private readonly PortalIdentityRepository $identities,
        private readonly PortalLinks $links,
        private readonly PortalMails $mails,
        private readonly MetadataRegistryInterface $metadata,
        private readonly FormRecordManagerInterface $formRecords,
        private readonly FormSheetsInterface $sheets,
        private readonly RecordUniqueValuesInterface $uniqueValues,
        private readonly WorkspaceRolesInterface $roles,
        private readonly AccessCheckerInterface $access,
        private readonly Security $security,
        private readonly TransactionRunner $transactions,
        private readonly PortalUserLimit $limit,
    ) {
    }

    /**
     * Opens the portal object's sign-up with the form (null closes it), the portal role given to
     * whoever signs up, and the domains their address must be of (none: any).
     *
     * Whoever is signed in must be able to create the records of every object of the form (the
     * sign-up creates them for strangers), and to grant the sign-up role whenever they open the
     * sign-up or change who gets the role (whoever signs up gets it: a role they couldn't grant
     * would reach its records through an account of their own).
     *
     * @param list<string> $domains "acme.com" or "@acme.com", any case
     *
     * @throws PortalRefused not a portal object, an unfit form, a role refused, or a domain that is none
     */
    public function configure(string $object, ?string $form, ?string $role, array $domains): PortalObject
    {
        $current = $this->objects->find($object)
            ?? throw new PortalRefused(new Message('portal.object.not_a_portal', '"%object%" is not a portal object.', ['object' => $object]));
        if (null !== $form) {
            $definition = $this->assertForm($current, $form);
            foreach ($definition->root->objects() as $written) {
                if (null !== $this->security->getUser() && !$this->access->canRecords($written, RecordAction::Create)) {
                    throw new PortalRefused(new Message('portal.signup.form_not_creatable', 'Signing up with this form creates records you may not create yourself.'));
                }
            }
        }
        if (null !== $role) {
            if (!\array_key_exists($role, $this->roles->roles(RoleAudience::Portal))) {
                throw new PortalRefused(new Message('portal.object.not_a_portal_role', '"%role%" is not a portal role.', ['role' => $role]));
            }
        }
        $domains = self::domains($domains);
        // Whoever opens the sign-up, or changes who signs up with the role (its form, its
        // domains, the role itself), hands the role to strangers, themselves included: so they
        // could grant it. Closing the sign-up is anyone's; reopening it is checked again.
        $changed = $form !== $current->signupForm || $role !== $current->signupRole || $domains !== $current->signupDomains;
        if (null !== $form && null !== $role && $changed && null !== $this->security->getUser() && !$this->access->canGrant($role)) {
            throw new PortalRefused(new Message('portal.access.role_not_grantable', 'This access gives portal roles you couldn\'t grant: ask someone who could.'));
        }
        $portalObject = $current->withSignup($form, $role, $domains);
        $this->objects->save($portalObject);

        return $portalObject;
    }

    /**
     * The forms the portal object's sign-up may use: rooted at the object, holding its email
     * field, and nothing a stranger can't fill.
     *
     * @return array<string, string> form name => label
     */
    public function fitForms(PortalObject $portalObject): array
    {
        $forms = [];
        foreach ($this->metadata->allForms() as $form) {
            try {
                $this->assertForm($portalObject, $form->name);
                $forms[$form->name] = $form->label;
            } catch (PortalRefused) {
                // Not offered: the settings page lists the fit ones only.
                continue;
            }
        }

        return $forms;
    }

    /**
     * The form of the portal object's sign-up, while it is open and the form still fit (a form
     * changed since may have become unfit: the sign-up is closed until it is fixed).
     */
    public function form(PortalObject $portalObject): ?FormDefinitionDto
    {
        if (null === $portalObject->signupForm) {
            return null;
        }
        try {
            return $this->assertForm($portalObject, $portalObject->signupForm);
        } catch (PortalRefused) {
            return null;
        }
    }

    /**
     * A stranger's sign-up: checked as the form would be saved, then kept until the address is
     * confirmed, its link mailed; or, the address being taken, a mail saying so. Either way the
     * caller answers the same.
     *
     * @param array<mixed> $data the sign-up form's data, as posted (FormSheetsInterface::NAME)
     *
     * No password yet: it is chosen on the confirmation's page (confirm()), by whoever holds the
     * mailbox. One chosen here would be whoever typed the address's, someone else's possibly:
     * the owner confirming would then open an account its author signs in to.
     *
     * @throws PortalRefused        the sign-up is closed
     * @throws FormValidationFailed the form's own errors, an address missing or of a domain refused
     * @throws MailNotSent          the sign-up is kept all the same: signing up again sends a new link
     */
    public function register(string $object, array $data): void
    {
        $portalObject = $this->objects->find($object);
        $form = null === $portalObject ? null : $this->form($portalObject);
        if (null === $portalObject || null === $form || null === $portalObject->emailField) {
            throw self::closed();
        }
        $data = self::withoutToken($data);
        $input = $this->sheets->input($form->name, $data);
        $emailPath = 'values.'.$portalObject->emailField;
        $email = $input->values[$portalObject->emailField] ?? null;
        $email = \is_string($email) ? trim($email) : '';
        if ('' === $email || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            // The form's own errors first (an address badly typed is one of them), else this one.
            $this->formRecords->check($form->name, $input);
            throw new FormValidationFailed([$emailPath => [new Message('portal.signup.email_required', 'Your email address is needed to sign up.')]]);
        }
        // The plan's portal users all there: no link mailed for a sign-up that couldn't be
        // confirmed. Told as closed: a stranger has no business with the workspace's plan.
        if ($this->limit->isFull()) {
            throw self::closed();
        }
        if (!$portalObject->allowsSignupOf($email)) {
            throw new FormValidationFailed([$emailPath => [new Message('portal.signup.domain_refused', 'Only the addresses of %domains% may sign up.', ['domains' => implode(', ', $portalObject->signupDomains)])]]);
        }
        // Taken: told by mail, never on the page. The form is checked all the same, the same
        // errors shown for a taken address as for a new one, but the email field's (its
        // uniqueness would tell).
        $taken = $this->isTaken($portalObject, $portalObject->emailField, $email);
        try {
            $this->formRecords->check($form->name, $input);
        } catch (FormValidationFailed $failure) {
            $errors = $failure->errors;
            if ($taken) {
                unset($errors[$emailPath]);
            }
            if ([] !== $errors) {
                throw new FormValidationFailed($errors);
            }
        }
        if ($taken) {
            $this->mails->sendSignupTaken($email, $object);

            return;
        }
        $signup = PortalSignup::of($object, $email, $data, new \DateTimeImmutable());
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->signups->replace($signup, hash('sha256', $token));
        $this->mails->sendSignup($signup->email, $object, $token, $signup->expiresAt);
    }

    /**
     * The sign-up of a link that still works, else null.
     */
    public function pending(string $token): ?PortalSignup
    {
        return $this->signups->pending(hash('sha256', $token), new \DateTimeImmutable());
    }

    /**
     * Follows a sign-up's link with the password chosen there: the form saved (the record and its
     * sections), the identity made with that password, active and verified, given the sign-up
     * role; in one transaction.
     *
     * @throws PortalRefused the link no longer works, the password too short, the sign-up closed (the plan's portal users all there too), the address taken meanwhile, or the form refusing what was filled (changed, or a value taken meanwhile)
     */
    public function confirm(string $token, string $password): PortalIdentity
    {
        $signup = $this->pending($token) ?? throw self::linkNotFound();
        $hash = $this->links->hash($password);
        $portalObject = $this->objects->find($signup->object);
        $form = null === $portalObject ? null : $this->form($portalObject);
        if (null === $portalObject || null === $form) {
            throw self::closed();
        }

        return $this->transactions->run(function () use ($signup, $portalObject, $form, $hash): PortalIdentity {
            // Taken first, in one statement: of two requests with the same link, one only goes on.
            if (!$this->signups->take($signup)) {
                throw self::linkNotFound();
            }
            if ($this->limit->isFull()) {
                throw self::closed();
            }
            if (null !== $this->identities->findByEmail($signup->object, $signup->email)) {
                throw new PortalRefused(new Message('portal.signup.taken_meanwhile', 'This address signs in to this portal already: use "Forgot your password?".'));
            }
            // The data as posted, through the sheet's controls again: what the stranger filled,
            // with the same conversions, checked against the form as it is now.
            try {
                $recordId = $this->formRecords->save($form->name, null, $this->sheets->input($form->name, $signup->data));
            } catch (FormValidationFailed) {
                throw self::noLongerValid();
            }
            $identity = PortalIdentity::signedUp($signup->email, $signup->object, $recordId, $hash, new \DateTimeImmutable());
            $this->identities->save($identity);
            // As the default role at an access given: skipped if it is no portal role any longer.
            $role = $portalObject->signupRole;
            if (null !== $role && \array_key_exists($role, $this->roles->roles(RoleAudience::Portal))) {
                $this->roles->setRoles($identity->rbacId(), [$role]);
            }

            return $identity;
        });
    }

    /**
     * The sign-ups whose link expired are deleted (portal:gc).
     *
     * @return int how many
     */
    public function collect(): int
    {
        return $this->signups->deleteExpired(new \DateTimeImmutable());
    }

    /**
     * The form may be the portal object's sign-up form: rooted at the object, holding its email
     * field (the identity's address is the record's), and no field a stranger can't fill alone:
     * a relation or a many-to-many would pick among records they may not see, a file would be
     * uploaded by anyone.
     *
     * @throws PortalRefused
     */
    private function assertForm(PortalObject $portalObject, string $name): FormDefinitionDto
    {
        if (!$this->metadata->hasForm($name)) {
            throw new PortalRefused(new Message('portal.signup.no_form', 'There is no form "%form%".', ['form' => $name]));
        }
        $form = $this->metadata->getForm($name);
        if ($form->root->object !== $portalObject->object) {
            throw new PortalRefused(new Message('portal.signup.form_not_of_object', 'The sign-up form must be one of this object\'s forms: "%form%" is not.', ['form' => $form->label]));
        }
        $object = $this->metadata->getObject($portalObject->object);
        if (null === $portalObject->emailField || !\in_array($portalObject->emailField, $form->root->fieldNames($object), true)) {
            throw new PortalRefused(new Message('portal.signup.form_without_email', 'The sign-up form must ask for the email field: "%form%" does not.', ['form' => $form->label]));
        }
        $this->assertFitNode($form->root);

        return $form;
    }

    /**
     * @throws PortalRefused
     */
    private function assertFitNode(FormNodeDto $node): void
    {
        $object = $this->metadata->getObject($node->object);
        foreach ($node->fieldNames($object) as $name) {
            $field = $object->fields[$name] ?? null;
            if (null !== $field && \in_array($field->type, self::UNFIT_TYPES, true)) {
                throw new PortalRefused(new Message('portal.signup.form_field_unfit', 'Strangers can\'t fill "%field%" on their own (a relation, a many-to-many, a file or a password field): leave it out of the sign-up form.', ['field' => $field->label]));
            }
        }
        foreach ($node->serviceFields as $serviceField) {
            if (\in_array($serviceField->type, self::UNFIT_TYPES, true)) {
                throw new PortalRefused(new Message('portal.signup.form_field_unfit', 'Strangers can\'t fill "%field%" on their own (a relation, a many-to-many, a file or a password field): leave it out of the sign-up form.', ['field' => $serviceField->label]));
            }
        }
        foreach ($node->sections as $section) {
            $this->assertFitNode($section);
        }
    }

    /**
     * An identity of the portal has the address, or a record holds it in a unique email field
     * (signing up would be refused for it).
     */
    private function isTaken(PortalObject $portalObject, string $emailField, string $email): bool
    {
        if (null !== $this->identities->findByEmail($portalObject->object, $email)) {
            return true;
        }
        $field = $this->metadata->getObject($portalObject->object)->fields[$emailField] ?? null;

        if (null === $field || !$field->isUnique) {
            return false;
        }

        // As typed, and lowercase (as an identity's address is stored, and mostly a record's).
        return null !== $this->uniqueValues->idOf($portalObject->object, $emailField, $email)
            || null !== $this->uniqueValues->idOf($portalObject->object, $emailField, PortalIdentity::normalize($email));
    }

    /**
     * @param list<string> $domains
     *
     * @return list<string>
     *
     * @throws PortalRefused one is no domain
     */
    private static function domains(array $domains): array
    {
        $clean = [];
        foreach ($domains as $domain) {
            $domain = mb_strtolower(ltrim(trim($domain), '@'));
            if ('' === $domain) {
                continue;
            }
            if (1 !== preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $domain)) {
                throw new PortalRefused(new Message('portal.signup.not_a_domain', '"%domain%" is not a domain (acme.com).', ['domain' => $domain]));
            }
            $clean[] = $domain;
        }

        return array_values(array_unique($clean));
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed> without a CSRF token: the sheet takes none (the page's form carries it)
     */
    private static function withoutToken(array $data): array
    {
        unset($data['_token']);

        return $data;
    }

    private static function closed(): PortalRefused
    {
        return new PortalRefused(new Message('portal.signup.closed', 'Signing up to this portal is closed.'));
    }

    private static function noLongerValid(): PortalRefused
    {
        return new PortalRefused(new Message('portal.signup.no_longer_valid', 'What you filled is no longer accepted (the form changed, or a value was taken meanwhile): sign up again.'));
    }

    private static function linkNotFound(): PortalRefused
    {
        return new PortalRefused(new Message('portal.link.not_found', 'This link is no longer valid: ask for a new one.'));
    }
}
