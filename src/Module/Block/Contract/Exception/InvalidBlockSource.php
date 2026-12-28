<?php

declare(strict_types=1);

namespace App\Module\Block\Contract\Exception;

use App\Shared\Message\Message;

/**
 * A block the app refuses: its name, or its definition.
 */
final class InvalidBlockSource extends \DomainException
{
    /**
     * @param non-empty-list<Message> $problems
     */
    public function __construct(
        public readonly array $problems,
    ) {
        parent::__construct(implode("\n", array_map(strval(...), $problems)));
    }
}
