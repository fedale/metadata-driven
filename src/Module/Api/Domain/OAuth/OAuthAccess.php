<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * An access token's grant, as the door finds it: the application, the member it acts for, what
 * it may do.
 */
final readonly class OAuthAccess
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public OAuthClient $client,
        public string $member,
        public array $scopes,
        public \DateTimeImmutable $expiresAt,
        public ?\DateTimeImmutable $revokedAt,
    ) {
    }
}
