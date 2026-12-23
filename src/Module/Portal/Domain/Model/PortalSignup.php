<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Model;

use Symfony\Component\Uid\Uuid;

/**
 * A sign-up waiting for its address to be confirmed: what the stranger filled in the portal
 * object's sign-up form (the request's data, as posted), and the hash of the password they chose.
 * Nothing else exists yet: the record and the identity are made once the link mailed to the
 * address is followed (PortalSignups::confirm()), so an address never confirmed leaves no record,
 * runs no workflow and takes no unique value.
 */
final readonly class PortalSignup
{
    /** How long its link works; it is collected afterwards (portal:gc). */
    public const string LIFETIME = '+1 day';

    /**
     * @param array<mixed> $data the sign-up form's data, as posted (no file: PortalSignups::assertForm())
     */
    public function __construct(
        public Uuid $id,
        public string $object,
        public string $email,
        public string $passwordHash,
        public array $data,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * @param array<mixed> $data
     */
    public static function of(string $object, string $email, string $passwordHash, array $data, \DateTimeImmutable $now): self
    {
        return new self(Uuid::v7(), $object, PortalIdentity::normalize($email), $passwordHash, $data, $now, $now->modify(self::LIFETIME));
    }
}
