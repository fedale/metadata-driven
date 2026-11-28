<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Exception;

use App\Module\User\Contract\Exception\UserException;

final class InvalidUser extends UserException
{
    public static function invalidEmail(string $email): self
    {
        return new self(\sprintf('"%s" is not a valid email address.', $email));
    }

    public static function emailTaken(string $email): self
    {
        return new self(\sprintf('A user with the email "%s" already exists.', $email));
    }

    public static function passwordTooShort(int $minLength): self
    {
        return new self(\sprintf('The password must have at least %d characters.', $minLength));
    }

    /**
     * @param list<string> $enabled
     */
    public static function unknownLocale(string $locale, array $enabled): self
    {
        return new self(\sprintf('"%s" is no language of the application (%s).', $locale, implode(', ', $enabled)));
    }

    /**
     * @param list<string> $themes
     */
    public static function unknownTheme(string $theme, array $themes): self
    {
        return new self(\sprintf('"%s" is no theme of the application (%s).', $theme, implode(', ', $themes)));
    }

    public static function unreadablePhoto(): self
    {
        return new self('This image cannot be read: send a JPEG, PNG or WebP picture.');
    }

    public static function twoFactorUnavailable(): self
    {
        return new self('Two-factor authentication is not available: SECURITY_TOTP_KEY is not set.');
    }

    public static function wrongTwoFactorCode(): self
    {
        return new self('This is not the code your app shows now: try the next one.');
    }

    public static function twoFactorSetupExpired(): self
    {
        return new self('Turning two-factor authentication on took too long: start again.');
    }

    public static function deletionEmailMismatch(): self
    {
        return new self('Type the email of your account exactly, to confirm.');
    }

    /**
     * @param list<string> $reasons
     */
    public static function cannotDelete(array $reasons): self
    {
        return new self('The account cannot be deleted. '.implode(' ', $reasons));
    }

    public static function wrongPassword(): self
    {
        return new self('This is not the password of the account.');
    }

    public static function tooManyTries(): self
    {
        return new self('Too many tries with this account\'s password: wait a quarter of an hour.');
    }

    public static function alreadyMember(string $email): self
    {
        return new self(\sprintf('%s is a member already.', $email));
    }

    public static function invitedByAnother(string $email, string $inviter): self
    {
        return new self(\sprintf('%s has an invitation pending, invited by %s: revoke it first.', $email, $inviter));
    }

    public static function invitationNotFound(): self
    {
        return new self('This invitation is no longer valid: ask for another one.');
    }

    public static function passwordResetNotFound(): self
    {
        return new self('This link to reset the password is no longer valid: ask for another one.');
    }

    public static function notFound(string $email): self
    {
        return new self(\sprintf('No user has the email "%s".', $email));
    }
}
