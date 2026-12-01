<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

/**
 * The signed-in account's own choices: a port, implemented by the User module, which keeps them in
 * the profile.
 */
interface AccountPreferencesInterface
{
    /** The account's choice; null: nobody signed in, or the account inherits. */
    public function chosen(Preference $preference): ?string;
}
