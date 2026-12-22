<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Model;

/**
 * An object whose records may sign in to the workspace's portal: each record is a person, given
 * an identity of its own (PortalIdentity). Its email field is where an identity takes its address
 * from, and is kept in step with; null once that field was purged, until another is chosen.
 */
final readonly class PortalObject
{
    public function __construct(
        public string $object,
        public ?string $emailField,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
