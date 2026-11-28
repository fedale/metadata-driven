<?php

declare(strict_types=1);

namespace App\Module\User\Application\Session;

/**
 * The signed-in user as the account page sees it: whose sessions to list, and which one is this
 * one. Implemented by the security user (Infrastructure), which the UI layer does not see.
 */
interface SignedInSession
{
    /** The account's id, a UUID. */
    public function getId(): string;

    /** This session's record in the registry; null before it has one. */
    public function getSessionId(): ?string;
}
