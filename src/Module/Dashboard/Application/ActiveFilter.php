<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\PageFilter;

/**
 * A filter of the page with what its reader chose.
 */
final readonly class ActiveFilter
{
    /**
     * @param string|null             $value   none chosen: every record
     * @param \DateTimeImmutable|null $from    a period's first day, at midnight in the reader's zone
     * @param \DateTimeImmutable|null $until   the first day after it
     * @param string                  $text    the choice, as its reader reads it
     * @param bool                    $offered whether the reader may read a field it is on, and so choose
     */
    public function __construct(
        public PageFilter $filter,
        public ?string $value,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $until = null,
        public string $text = '',
        public bool $offered = true,
    ) {
    }

    /** Whether it holds any record back: a custom period without days doesn't. */
    public function isActive(): bool
    {
        return null !== $this->value && (PageFilter::CUSTOM !== $this->value || null !== $this->from || null !== $this->until);
    }
}
