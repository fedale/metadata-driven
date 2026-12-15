<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

use App\Shared\Message\Message;

/**
 * What is wrong in a rule, and where: the path of the comparison or group, the indexes from the
 * top ("" for the rule itself, "1" for its second condition, "1.0" for the first of that group).
 */
final readonly class RuleProblem
{
    public function __construct(
        public string $path,
        public Message $message,
    ) {
    }
}
