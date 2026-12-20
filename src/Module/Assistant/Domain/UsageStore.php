<?php

declare(strict_types=1);

namespace App\Module\Assistant\Domain;

/**
 * The tokens the assistant used, per workspace and day (core.assistant_usage).
 */
interface UsageStore
{
    /** Adds tokens to the current workspace's day. */
    public function count(int $tokens): void;

    /** The current workspace's tokens of this calendar month. */
    public function thisMonth(): int;
}
