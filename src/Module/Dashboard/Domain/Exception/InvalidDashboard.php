<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Exception;

use App\Shared\Message\Message;

/**
 * A dashboard that can't be saved: everything wrong with its name or its definition.
 */
final class InvalidDashboard extends \DomainException
{
    /**
     * @param non-empty-list<Message> $problems
     * @param bool                    $ofName   whether they are its name's, not its definition's
     */
    public function __construct(
        public readonly array $problems,
        public readonly bool $ofName = false,
    ) {
        parent::__construct(implode("\n", array_map(strval(...), $problems)));
    }
}
