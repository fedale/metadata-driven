<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Dto;

/**
 * A page of the installation's accounts, and how many match in all.
 */
final readonly class AccountList
{
    /**
     * @param list<Account> $accounts
     */
    public function __construct(
        public array $accounts,
        public int $total,
    ) {
    }
}
