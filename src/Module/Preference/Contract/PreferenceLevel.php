<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

/**
 * Where a preference's value comes from, most specific first.
 */
enum PreferenceLevel: string
{
    /** The signed-in user's own choice, the same in every workspace. */
    case Account = 'account';

    /** The workspace's, for its members and its pages before signing in. */
    case Workspace = 'workspace';

    /** The system's, the default of every workspace and of the console. */
    case System = 'system';

    /** Nobody chose: the browser's language, the device's theme. */
    case Automatic = 'automatic';
}
