<?php

declare(strict_types=1);

namespace App\Module\User\Application\Session;

/**
 * The "keep me signed in" tokens (core.rememberme_token, Symfony's persistent tokens), beyond what
 * Symfony's token provider does itself.
 */
interface RememberMeTokens
{
    public function delete(string $series): void;

    /**
     * Deletes every token of the account (its email, the tokens' username).
     */
    public function deleteFor(string $email): void;

    /**
     * Deletes the tokens not used since $before: their cookies have expired.
     *
     * @return int the tokens deleted
     */
    public function deleteUnusedSince(\DateTimeImmutable $before): int;
}
