<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

use App\Module\Api\Domain\OAuth\OAuthClient;

/** An application just registered, and its secret, shown this once (null for a public one). */
final readonly class RegisteredApp
{
    public function __construct(
        public OAuthClient $client,
        #[\SensitiveParameter]
        public ?string $secret,
    ) {
    }
}
