<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The body of POST /api/v1/conversations/<id>/read.
 */
final readonly class ReadUpTo
{
    public function __construct(
        /** Of the last message read. */
        #[Assert\PositiveOrZero]
        public int $position,
    ) {
    }
}
