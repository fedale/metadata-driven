<?php

declare(strict_types=1);

namespace App\Module\Api\Application;

/**
 * A token that opens no door: no key's, a key revoked or expired, or one whose role its maker can
 * no longer give; an application's access token unknown, expired or revoked. The message is safe to send back to the client.
 */
final class ApiKeyRefused extends \RuntimeException
{
    public static function invalid(): self
    {
        return new self('The API key is not valid.');
    }

    public static function revoked(): self
    {
        return new self('The API key was revoked.');
    }

    public static function expired(): self
    {
        return new self('The API key has expired.');
    }

    public static function roleNoLongerGiven(string $role): self
    {
        return new self(\sprintf('The API key acts as %s, which whoever made it can no longer give (or they left the workspace, or their account was deactivated).', $role));
    }

    public static function ownerNoLongerAllowed(): self
    {
        return new self('The personal token\'s member may no longer use one: they lost the permission api.tokens, left the workspace, or their account was deactivated.');
    }

    public static function appToken(string $reason): self
    {
        return new self(\sprintf('The access token is not valid: %s.', $reason));
    }
}
