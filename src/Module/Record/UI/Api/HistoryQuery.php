<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The query of GET /api/v1/objects/<object>/records/<id>/history.
 */
final readonly class HistoryQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: RecordApiController::HISTORY_MAX_LIMIT)]
        public int $limit = 20,
        /** Where the page starts: the meta.next of the page before. */
        #[Assert\PositiveOrZero]
        public int $offset = 0,
    ) {
    }
}
