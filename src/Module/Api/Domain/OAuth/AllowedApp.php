<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * An application a member allowed, as their account page lists it: what it may do, since when,
 * until when its last grant lasts.
 */
final readonly class AllowedApp
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public OAuthClient $client,
        public array $scopes,
        public \DateTimeImmutable $since,
        public \DateTimeImmutable $until,
    ) {
    }
}
