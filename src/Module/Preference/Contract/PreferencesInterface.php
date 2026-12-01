<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

use App\Module\Preference\Contract\Dto\ResolvedPreference;

/**
 * The preferences of the current request: the account's choice, else the workspace's, else the
 * system's, else automatic. The account's choice is the caller's to pass (the User module keeps it
 * in the profile); the workspace is the request's (none on the console).
 */
interface PreferencesInterface
{
    /** The fedale/setting-bundle namespace of the workspace's and the system's values. */
    public const string NAMESPACE = 'app.preferences';

    /**
     * A value any level may choose: the browser's language, the device's theme, even where a level
     * above chose one.
     */
    public const string AUTO = 'auto';

    /**
     * @param string|null $account the account's choice; null (or a value no longer offered) inherits
     */
    public function resolve(Preference $preference, ?string $account): ResolvedPreference;

    /**
     * The values a level may choose, AUTO left out: the themes, the enabled locales.
     *
     * @return list<string>
     */
    public function values(Preference $preference): array;

    /**
     * The value stored at a level, without inheritance; null: none (it inherits). The workspace's is
     * null on the console. Not for the account's level, which the caller keeps.
     */
    public function storedAt(Preference $preference, PreferenceLevel $level): ?string;

    /**
     * What a level inherits from the levels above it: for the account's, the workspace's or the
     * system's; for the workspace's, the system's.
     */
    public function inheritedBy(Preference $preference, PreferenceLevel $level): ResolvedPreference;

    /** Whether the request is a workspace's; false on the console and for a system command. */
    public function hasWorkspace(): bool;
}
