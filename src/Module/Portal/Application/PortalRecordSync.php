<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Module\Portal\Domain\Model\PortalLinkKind;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\Event\RecordWriting;
use App\Module\Record\Contract\Event\RecordWritten;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\Message;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * An identity follows its record: the record deleted, the access goes; the record's email
 * changed, the identity's changes too, unverified until the link mailed to the new address is
 * followed. A write that would leave the identity with no address, or with another identity's,
 * is refused before it is made.
 *
 * Moving the address moves the sign-in: whoever then holds the new mailbox can have a password
 * reset mailed there and sign in as the record. So a member changes it only holding
 * admin.portal, as giving the access takes; a member who may edit the record but not its portal
 * access is refused, a workflow run before the write included: its steps run in their request.
 * With no one signed in (a command, a workflow run queued after a write) the change goes
 * through, as no record permission is checked either: the workflow's author, who could give its
 * steps the permissions, decided it. The user is read per write, never
 * kept: the service lives across requests in a worker.
 *
 * Writes that dispatch no events (a package's seeds, a workflow run told not to) are not
 * followed: they never touch the people of a portal in practice.
 */
final class PortalRecordSync
{
    private const int LAST = -1000;

    public function __construct(
        private readonly PortalIdentityRepository $identities,
        private readonly PortalObjects $objects,
        private readonly PortalAccess $access,
        private readonly PortalLinks $links,
        private readonly LoggerInterface $logger,
        private readonly AccessCheckerInterface $permissions,
        private readonly Security $security,
    ) {
    }

    /**
     * Last of RecordWriting's listeners: they may change the values (a workflow run before the
     * write sets a field), and the checks are on the values the write will store, not on the
     * ones given.
     */
    #[AsEventListener(priority: self::LAST)]
    public function onWriting(RecordWriting $event): void
    {
        $emailField = $this->objects->find($event->objectName)?->emailField;
        if (RecordWriteAction::Update !== $event->action || null === $event->id || null === $emailField || !\array_key_exists($emailField, $event->values())) {
            return;
        }
        $identity = $this->identities->findByRecord($event->objectName, $event->id);
        if (null === $identity) {
            return;
        }
        $email = $event->values()[$emailField];
        if (!\is_string($email) || false === filter_var(trim($email), \FILTER_VALIDATE_EMAIL)) {
            $event->refuse(new Message('portal.sync.email_required', 'This record signs in to the portal: its email can\'t be emptied. Remove its portal access first.'));

            return;
        }
        if (PortalIdentity::normalize($email) !== $identity->email() && null !== $this->security->getUser() && !$this->permissions->holds(Permissions::PORTAL)) {
            $event->refuse(new Message('portal.sync.email_needs_portal', 'This record signs in to the portal: changing its email moves its sign-in, which needs the admin.portal permission.'));

            return;
        }
        try {
            $this->access->assertEmailFree($event->objectName, $email, $identity);
        } catch (PortalRefused $refused) {
            $event->refuse($refused->text);
        }
    }

    #[AsEventListener]
    public function onWritten(RecordWritten $event): void
    {
        if (RecordWriteAction::Delete === $event->action) {
            $identity = $this->identities->findByRecord($event->objectName, $event->id);
            if (null !== $identity) {
                $this->identities->delete($identity);
            }

            return;
        }
        $emailField = $this->objects->find($event->objectName)?->emailField;
        if (RecordWriteAction::Update !== $event->action || null === $emailField || !\in_array($emailField, $event->changed, true)) {
            return;
        }
        $identity = $this->identities->findByRecord($event->objectName, $event->id);
        $email = $event->record->get($emailField);
        if (null === $identity || !\is_string($email) || PortalIdentity::normalize($email) === $identity->email()) {
            return;
        }
        $identity->changeEmail($email);
        $this->identities->save($identity);
        try {
            // Still invited: the invitation goes to the new address instead (a new link replaces
            // the one mailed to the old address, which stops working).
            $this->links->issue($identity, PortalIdentityStatus::Invited === $identity->status() ? PortalLinkKind::Invitation : PortalLinkKind::Verification);
        } catch (MailNotSent $e) {
            // The address changed all the same; a reset from the back office mails it again.
            $this->logger->error('The verification email of a portal identity could not be sent: {message}', ['message' => $e->getMessage()]);
        }
    }
}
