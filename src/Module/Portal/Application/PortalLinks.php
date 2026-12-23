<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Portal\Contract\Event\PortalPasswordChanged;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Model\PortalLinkKind;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Portal\Domain\Repository\PortalLinkRepository;
use App\Shared\Mail\MailNotSent;
use App\Shared\Message\Message;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The links mailed to portal identities: issued (and mailed), opened, followed. A token is 32
 * random bytes, base64url (43 characters), stored as its SHA-256; a link works once, for its
 * kind's lifetime, and only for an identity still active.
 */
final class PortalLinks
{
    /** As for the members (UserManager::MIN_PASSWORD_LENGTH). */
    public const int MIN_PASSWORD_LENGTH = 12;

    /** The hasher of the portal's passwords (security.yaml, password_hashers). */
    public const string HASHER = 'portal';

    public function __construct(
        private readonly PortalLinkRepository $links,
        private readonly PortalIdentityRepository $identities,
        private readonly PortalMails $mails,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly EventDispatcherInterface $events,
    ) {
    }

    /**
     * A new link for the identity, replacing its pending ones, mailed to its address.
     *
     * @throws MailNotSent the link is stored all the same: sending it again replaces it
     */
    public function issue(PortalIdentity $identity, PortalLinkKind $kind): void
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = new \DateTimeImmutable();
        $expiresAt = $now->modify($kind->lifetime());
        $this->links->replace($identity->id, hash('sha256', $token), $kind, $now, $expiresAt);
        $this->mails->send($identity->email(), $kind, $token, $expiresAt);
    }

    /**
     * The identity and the kind of a link that still works, else null.
     *
     * @return array{identity: PortalIdentity, kind: PortalLinkKind}|null
     */
    public function open(string $token): ?array
    {
        $pending = $this->links->pending(hash('sha256', $token), new \DateTimeImmutable());
        $identity = null === $pending ? null : $this->identities->find($pending['identity']);
        if (null === $pending || null === $identity || !$identity->isActive()) {
            return null;
        }

        return ['identity' => $identity, 'kind' => $pending['kind']];
    }

    /**
     * Follows an invitation's or a reset's link with the password chosen: the link is used, the
     * password set, the address verified (the link was mailed to it).
     *
     * @throws PortalRefused the link no longer works, or the password is too short
     */
    public function choosePassword(string $token, string $password): PortalIdentity
    {
        $link = $this->open($token);
        if (null === $link || !$link['kind']->setsPassword()) {
            throw self::linkNotFound();
        }
        $hash = $this->hash($password);
        // Used first, in one statement: of two requests with the same link, one only goes on.
        if (!$this->links->use(hash('sha256', $token), new \DateTimeImmutable())) {
            throw self::linkNotFound();
        }
        $identity = $link['identity'];
        $identity->choosePassword($hash, new \DateTimeImmutable());
        $this->identities->save($identity);
        $this->events->dispatch(new PortalPasswordChanged($identity->rbacId()));

        return $identity;
    }

    /**
     * Follows a verification's link: the identity's new address is confirmed.
     *
     * @throws PortalRefused the link no longer works
     */
    public function verify(string $token): PortalIdentity
    {
        $link = $this->open($token);
        if (null === $link || PortalLinkKind::Verification !== $link['kind'] || !$this->links->use(hash('sha256', $token), new \DateTimeImmutable())) {
            throw self::linkNotFound();
        }
        $identity = $link['identity'];
        $identity->verifyEmail(new \DateTimeImmutable());
        $this->identities->save($identity);

        return $identity;
    }

    /**
     * The hash of a new password, long enough: chosen through a link, typed by an admin, or
     * changed by the person.
     *
     * @throws PortalRefused too short
     */
    public function hash(string $password): string
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new PortalRefused(new Message('portal.password.too_short', 'The password must be at least %min% characters long.', ['min' => self::MIN_PASSWORD_LENGTH]));
        }

        return $this->hashers->getPasswordHasher(self::HASHER)->hash($password);
    }

    /** Whether the password is the identity's current one. */
    public function isCurrent(PortalIdentity $identity, string $password): bool
    {
        $hash = $identity->passwordHash();

        return null !== $hash && $this->hashers->getPasswordHasher(self::HASHER)->verify($hash, $password);
    }

    public function hasPendingInvitation(PortalIdentity $identity): bool
    {
        return $this->links->hasPendingInvitation($identity->id, new \DateTimeImmutable());
    }

    private static function linkNotFound(): PortalRefused
    {
        return new PortalRefused(new Message('portal.link.not_found', 'This link is no longer valid: ask for a new one.'));
    }
}
