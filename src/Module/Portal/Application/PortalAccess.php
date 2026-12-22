<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Module\Portal\Domain\Model\PortalLinkKind;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\Message;
use Symfony\Component\Uid\Uuid;

/**
 * The portal access of a portal object's records, as the back office gives and takes it: an
 * identity made from the record's email and invited, deactivated and activated, a reset sent,
 * the access removed. The caller checks the permission (admin.portal); the record is read as the
 * caller may read it.
 */
final class PortalAccess
{
    public function __construct(
        private readonly PortalIdentityRepository $identities,
        private readonly PortalObjects $objects,
        private readonly PortalLinks $links,
        private readonly RecordFinderInterface $records,
    ) {
    }

    public function find(string $id): ?PortalIdentity
    {
        return Uuid::isValid($id) ? $this->identities->find(Uuid::fromString($id)) : null;
    }

    public function ofRecord(string $object, string $recordId): ?PortalIdentity
    {
        return $this->identities->findByRecord($object, $recordId);
    }

    public function byEmail(string $email): ?PortalIdentity
    {
        return $this->identities->findByEmail($email);
    }

    /**
     * @return list<PortalIdentity> by email
     */
    public function all(?string $object = null): array
    {
        return $this->identities->all($object);
    }

    /**
     * Gives the record access: an identity with the record's email, invited by mail to choose
     * its password.
     *
     * @throws PortalRefused not a portal object, no email field, no such record, access already given, no valid or a taken email
     * @throws MailNotSent   the access is given all the same: resend the invitation
     */
    public function give(string $object, string $recordId): PortalIdentity
    {
        $portalObject = $this->objects->find($object)
            ?? throw new PortalRefused(new Message('portal.access.not_a_portal_object', 'The records of this object may not sign in to the portal.'));
        if (null === $portalObject->emailField) {
            throw new PortalRefused(new Message('portal.access.no_email_field', 'Choose the email field of the object first, in its portal settings.'));
        }
        $record = $this->records->find($object, $recordId)
            ?? throw new PortalRefused(new Message('portal.access.record_not_found', 'There is no such record.'));
        if (null !== $this->identities->findByRecord($object, $record->id)) {
            throw new PortalRefused(new Message('portal.access.already_given', 'This record already has portal access.'));
        }
        $email = $record->get($portalObject->emailField);
        if (!\is_string($email) || false === filter_var(trim($email), \FILTER_VALIDATE_EMAIL)) {
            throw new PortalRefused(new Message('portal.access.no_email', 'The record has no valid email address to invite.'));
        }
        $this->assertEmailFree($email);

        $identity = PortalIdentity::invite($email, $object, $record->id, new \DateTimeImmutable());
        $this->identities->save($identity);
        $this->links->issue($identity, PortalLinkKind::Invitation);

        return $identity;
    }

    /**
     * @throws PortalRefused no longer invited
     * @throws MailNotSent
     */
    public function resendInvitation(PortalIdentity $identity): void
    {
        if (PortalIdentityStatus::Invited !== $identity->status()) {
            throw new PortalRefused(new Message('portal.access.not_invited', 'This access is no longer waiting for its password.'));
        }
        $this->links->issue($identity, PortalLinkKind::Invitation);
    }

    /**
     * A reset's link, mailed: from the back office, or from "Forgot your password?".
     *
     * @throws PortalRefused not active
     * @throws MailNotSent
     */
    public function sendReset(PortalIdentity $identity): void
    {
        if (PortalIdentityStatus::Active !== $identity->status()) {
            throw new PortalRefused(new Message('portal.access.not_active', 'Only an active access can reset its password.'));
        }
        $this->links->issue($identity, PortalLinkKind::Reset);
    }

    public function deactivate(PortalIdentity $identity): void
    {
        $identity->deactivate();
        $this->identities->save($identity);
    }

    public function activate(PortalIdentity $identity): void
    {
        $identity->activate();
        $this->identities->save($identity);
    }

    public function remove(PortalIdentity $identity): void
    {
        $this->identities->delete($identity);
    }

    /**
     * The address is no other identity's: the portal signs in by email.
     *
     * @throws PortalRefused another identity has it
     */
    public function assertEmailFree(string $email, ?PortalIdentity $except = null): void
    {
        $holder = $this->identities->findByEmail($email);
        if (null !== $holder && (null === $except || !$holder->id->equals($except->id))) {
            throw new PortalRefused(new Message('portal.access.email_taken', 'Another record already signs in to the portal with %email%.', ['email' => PortalIdentity::normalize($email)]));
        }
    }
}
