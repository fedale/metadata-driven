<?php

declare(strict_types=1);

namespace App\Module\Portal\Contract\Dto;

/**
 * A portal identity as other modules see it: never its password.
 */
final readonly class PortalIdentityView
{
    public function __construct(
        /** "portal:<id>": its RBAC id, and the identifier it acts with. */
        public string $identifier,
        public string $id,
        public string $email,
        public string $object,
        public string $recordId,
        /** Whether a link mailed to the address was followed (an invitation, a reset, a verification, a sign-up). */
        public bool $emailVerified = false,
        /** When it last signed in to its portal: when it authenticated, to an OpenID Connect client. */
        public ?\DateTimeImmutable $lastLoginAt = null,
    ) {
    }
}
