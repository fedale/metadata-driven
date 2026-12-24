<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Exception;

use App\Module\User\Contract\Exception\UserException;
use App\Shared\Message\Message;
use App\Shared\Message\MessageList;

/**
 * The accounts' refusals, each a Message (key, English text, parameters): translated by key in
 * translations/errors.<locale>.yaml, under "user".
 */
final class InvalidUser extends UserException
{
    public static function invalidEmail(string $email): self
    {
        return new self(new Message('user.invalid_email', '"%email%" is not a valid email address.', ['email' => $email]));
    }

    public static function emailTaken(string $email): self
    {
        return new self(new Message('user.email_taken', 'A user with the email "%email%" already exists.', ['email' => $email]));
    }

    public static function passwordTooShort(int $minLength): self
    {
        return new self(new Message('user.password_too_short', 'The password must have at least %length% characters.', ['length' => $minLength]));
    }

    /**
     * @param list<string> $enabled
     */
    public static function unknownLocale(string $locale, array $enabled): self
    {
        return new self(new Message('user.unknown_locale', '"%locale%" is no language of the application (%locales%).', ['locale' => $locale, 'locales' => implode(', ', $enabled)]));
    }

    /**
     * @param list<string> $themes
     */
    public static function unknownTheme(string $theme, array $themes): self
    {
        return new self(new Message('user.unknown_theme', '"%theme%" is no theme of the application (%themes%).', ['theme' => $theme, 'themes' => implode(', ', $themes)]));
    }

    public static function unknownFormat(string $format, string $value): self
    {
        return new self(new Message('user.unknown_format', '"%value%" is no value of the format %format%.', ['value' => $value, 'format' => $format]));
    }

    public static function unreadablePhoto(): self
    {
        return new self(new Message('user.unreadable_photo', 'This image cannot be read: send a JPEG, PNG or WebP picture.'));
    }

    public static function twoFactorUnavailable(): self
    {
        return new self(new Message('user.two_factor.unavailable', 'Two-factor authentication is not available: SECURITY_TOTP_KEY is not set.'));
    }

    public static function wrongTwoFactorCode(): self
    {
        return new self(new Message('user.two_factor.wrong_code', 'This is not the code your app shows now: try the next one.'));
    }

    public static function twoFactorSetupExpired(): self
    {
        return new self(new Message('user.two_factor.setup_expired', 'Turning two-factor authentication on took too long: start again.'));
    }

    public static function passkeyRefused(): self
    {
        return new self(new Message('user.passkey.refused', 'The passkey could not be checked: try again.'));
    }

    public static function passkeyExpired(): self
    {
        return new self(new Message('user.passkey.expired', 'Adding the passkey took too long: start again.'));
    }

    public static function passkeyUnavailable(): self
    {
        return new self(new Message('user.passkey.unavailable', 'Passkeys are not available at this address.'));
    }

    public static function passkeyNotFound(): self
    {
        return new self(new Message('user.passkey.not_found', 'This passkey is no longer there.'));
    }

    public static function passkeyName(int $maxLength): self
    {
        return new self(new Message('user.passkey.name', 'Give the passkey a name of %length% characters at most.', ['length' => $maxLength]));
    }

    public static function deletionEmailMismatch(): self
    {
        return new self(new Message('user.deletion.email_mismatch', 'Type the email of your account exactly, to confirm.'));
    }

    /**
     * @param list<Message> $reasons
     */
    public static function cannotDelete(array $reasons): self
    {
        return new self(new Message('user.deletion.refused', 'The account cannot be deleted. %reasons%', ['reasons' => new MessageList($reasons, ' ')]));
    }

    public static function onlySystemAdmin(): self
    {
        return new self(new Message('user.deactivation.only_system_admin', 'It is the only system admin who can sign in: make another one first (system:admin grant).'));
    }

    public static function wrongPassword(): self
    {
        return new self(new Message('user.wrong_password', 'This is not the password of the account.'));
    }

    public static function tooManyTries(): self
    {
        return new self(new Message('user.too_many_tries', 'Too many tries with this account\'s password: wait a quarter of an hour.'));
    }

    public static function alreadyMember(string $email): self
    {
        return new self(new Message('user.already_member', '%email% is a member already.', ['email' => $email]));
    }

    public static function invitedByAnother(string $email, string $inviter): self
    {
        return new self(new Message('user.invited_by_another', '%email% has an invitation pending, invited by %inviter%: revoke it first.', ['email' => $email, 'inviter' => $inviter]));
    }

    public static function invitationNotFound(): self
    {
        return new self(new Message('user.invitation_not_found', 'This invitation is no longer valid: ask for another one.'));
    }

    public static function passwordResetNotFound(): self
    {
        return new self(new Message('user.password_reset_not_found', 'This link to reset the password is no longer valid: ask for another one.'));
    }

    public static function sameEmail(): self
    {
        return new self(new Message('user.same_email', 'This is the account\'s email already.'));
    }

    public static function emailChangeNotFound(): self
    {
        return new self(new Message('user.email_change_not_found', 'This link to change the email is no longer valid: ask for another one.'));
    }

    public static function notFound(string $email): self
    {
        return new self(new Message('user.not_found', 'No user has the email "%email%".', ['email' => $email]));
    }
}
