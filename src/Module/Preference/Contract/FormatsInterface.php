<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

use App\Module\Preference\Contract\Dto\Formats;

/**
 * The formats of dates, times and numbers, resolved like every preference: the account's, else
 * the workspace's, else the system's, else automatic (docs/settings.md).
 */
interface FormatsInterface
{
    /**
     * The browser's time zone, written by the page's JavaScript: the automatic time zone of the
     * requests that send it.
     */
    public const string TIMEZONE_COOKIE = 'md_tz';

    /** The time zone where nothing better is known: no choice, no browser (an email). */
    public const string FALLBACK_TIMEZONE = 'UTC';

    /**
     * For this request: the signed-in account's choices, the request's language, and for an
     * automatic time zone the browser's.
     */
    public function current(): Formats;

    /**
     * For an account that is not this request's (the recipient of an email): its choices, and the
     * workspace's and the system's of this request; an automatic time zone is FALLBACK_TIMEZONE.
     *
     * @param array<string, string|null> $choices a Preference's value => the account's choice
     */
    public function forAccount(array $choices, string $locale): Formats;
}
