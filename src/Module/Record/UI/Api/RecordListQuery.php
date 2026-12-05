<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The query of GET /api/v1/objects/<object>/records (docs/api.md, "Listing records").
 */
final readonly class RecordListQuery
{
    public const int MAX_LIMIT = 200;

    /**
     * @param array<string, string|array<string, string>> $filter filter[<field>][<operator>]=<value>, or filter[<field>]=<value> for eq
     */
    public function __construct(
        #[Assert\Range(min: 1, max: self::MAX_LIMIT)]
        public int $limit = 50,
        /** The cursor of the page before (its meta.next). */
        public ?string $after = null,
        /** A field to sort on, "-" in front going down; the oldest first without. */
        #[Assert\Regex('/^-?[a-z][a-z0-9_]*$/')]
        public ?string $sort = null,
        /** The object's search, as the grid's search box. */
        #[Assert\Length(max: 200)]
        public ?string $q = null,
        public array $filter = [],
    ) {
    }
}
