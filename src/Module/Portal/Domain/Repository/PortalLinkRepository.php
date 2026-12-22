<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Repository;

use App\Module\Portal\Domain\Model\PortalLinkKind;
use Symfony\Component\Uid\Uuid;

/**
 * The links mailed to portal identities (portal_password_link), kept as the SHA-256 of their
 * token: the token itself is in the mail only.
 */
interface PortalLinkRepository
{
    /** Deletes the identity's pending links, of any kind, then stores this one. */
    public function replace(Uuid $identityId, string $tokenHash, PortalLinkKind $kind, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void;

    /**
     * The link's identity and kind, if it is neither used nor expired.
     *
     * @return array{identity: Uuid, kind: PortalLinkKind}|null
     */
    public function pending(string $tokenHash, \DateTimeImmutable $now): ?array;

    /** Marks it used, in one statement: false if it was used or had expired meanwhile. */
    public function use(string $tokenHash, \DateTimeImmutable $now): bool;

    /** Whether the identity has an invitation neither used nor expired. */
    public function hasPendingInvitation(Uuid $identityId, \DateTimeImmutable $now): bool;
}
