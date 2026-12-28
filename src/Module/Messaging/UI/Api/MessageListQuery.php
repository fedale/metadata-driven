<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The query of GET /api/v1/conversations/<id>/messages.
 */
final readonly class MessageListQuery
{
    public const int MAX_LIMIT = 100;

    public function __construct(
        #[Assert\Range(min: 1, max: self::MAX_LIMIT)]
        public int $limit = 50,
        /** The messages before this position: the page before's meta.next. */
        #[Assert\Positive]
        public ?int $before = null,
        /** What was sent or changed since this revision, instead of a page. */
        #[Assert\PositiveOrZero]
        public ?int $since = null,
    ) {
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if (null !== $this->before && null !== $this->since) {
            $context->buildViolation('Ask for "before" or for "since", not both.')->atPath('since')->addViolation();
        }
    }
}
