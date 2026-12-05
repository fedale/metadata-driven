<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

use App\Module\Api\Domain\ApiKey;

/**
 * A key just made, with its token: shown once, never again.
 */
final readonly class IssuedApiKey
{
    public function __construct(
        public ApiKey $key,
        public string $token,
    ) {
    }
}
