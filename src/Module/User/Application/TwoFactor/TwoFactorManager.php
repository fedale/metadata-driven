<?php

declare(strict_types=1);

namespace App\Module\User\Application\TwoFactor;

use App\Module\User\Application\Session\UserSessions;
use App\Module\User\Domain\Exception\InvalidUser;
use App\Module\User\Domain\Model\User;
use App\Module\User\Domain\Repository\BackupCodeRepository;
use App\Module\User\Domain\Repository\UserRepository;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Two-factor authentication of the accounts (docs/access.md, "Two-factor authentication"): an
 * authenticator app's codes (TOTP: 6 digits, 30 seconds, SHA-1, what every app reads), and 10
 * backup codes, each usable once. Turned on from the account page by a first code of the app;
 * turned off, or new backup codes made, with the password.
 *
 * The sign-in itself is scheb/2fa-bundle's (security.yaml, scheb_2fa.yaml), which reads the key
 * from the security user and the backup codes through checkBackupCode().
 */
final class TwoFactorManager
{
    public const int BACKUP_CODES = 10;

    /** The backup codes' alphabet: no 0/O, 1/l to confuse. */
    private const string ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(
        private readonly UserRepository $users,
        private readonly BackupCodeRepository $backupCodes,
        private readonly TotpKeyBox $keys,
        private readonly PasswordHasherFactoryInterface $hashers,
        // config/packages/rate_limiter.yaml: the same tries as changing the password.
        private readonly RateLimiterFactoryInterface $passwordChangeLimiter,
        private readonly ClockInterface $clock,
        private readonly UserSessions $sessions,
        #[Autowire(param: 'app.mail.sender_name')]
        private readonly string $issuer,
        #[Autowire(param: 'app.security.totp_leeway')]
        private readonly int $leeway,
    ) {
    }

    /**
     * @return int<0, max>
     */
    private function leeway(): int
    {
        return max(0, $this->leeway);
    }

    public function status(string $email): TwoFactorStatus
    {
        $user = $this->user($email);

        return new TwoFactorStatus(
            $user->isTotpEnabled(),
            $user->getTotpEnabledAt(),
            $user->isTotpEnabled() ? $this->backupCodes->count($user->getId()) : 0,
            $this->keys->isConfigured(),
        );
    }

    /**
     * A new key for an authenticator app, in base32: kept by the caller until confirmed.
     */
    public function newSecret(): string
    {
        if (!$this->keys->isConfigured()) {
            throw InvalidUser::twoFactorUnavailable();
        }

        return TOTP::generate($this->clock)->getSecret();
    }

    /**
     * What the QR code holds: the otpauth:// address an authenticator app reads.
     */
    public function provisioningUri(string $email, #[\SensitiveParameter] string $secret): string
    {
        $totp = $this->totp($secret);
        $totp->setLabel('' !== $email ? $email : throw InvalidUser::notFound($email));
        if ('' !== $this->issuer) {
            $totp->setIssuer($this->issuer);
        }

        return $totp->getProvisioningUri();
    }

    /**
     * Turns it on, with the account's password (a session left open is no way to tie the account to
     * someone else's app) and a right code of the app for the key. Every other session of the
     * account is signed out, with its "keep me signed in" cookie: one signed in with the password
     * alone, perhaps by whoever made the account turn 2FA on, does not go on.
     *
     * @param string|null $keepSessionId the session that turns it on, which goes on
     *
     * @return list<string> the backup codes, shown once
     */
    public function enable(string $email, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $secret, string $code, ?string $keepSessionId = null): array
    {
        $user = $this->userWithPassword($email, $password);
        $digits = self::digits($code);
        if ('' === $digits || !$this->totp($secret)->verify($digits, null, $this->leeway())) {
            throw InvalidUser::wrongTwoFactorCode();
        }
        $user->enableTotp($this->keys->encrypt($secret), $this->clock->now());
        $this->users->save($user);
        $this->sessions->revokeAll($user->getId()->toRfc4122(), $keepSessionId ?? '');

        return $this->newBackupCodes($user);
    }

    /**
     * @return list<string> the new backup codes, shown once; the others no longer work
     */
    public function regenerateBackupCodes(string $email, #[\SensitiveParameter] string $password): array
    {
        $user = $this->userWithPassword($email, $password);
        if (!$user->isTotpEnabled()) {
            return [];
        }

        return $this->newBackupCodes($user);
    }

    public function disable(string $email, #[\SensitiveParameter] string $password): void
    {
        $this->turnOff($this->userWithPassword($email, $password));
    }

    /**
     * Turns it off without the password: for a system admin, from the command line, when an
     * account lost its app and its backup codes.
     */
    public function disableWithoutPassword(string $email): bool
    {
        $user = $this->user($email);
        if (!$user->isTotpEnabled()) {
            return false;
        }
        $this->turnOff($user);

        return true;
    }

    public function forgetTrustedDevices(string $email): void
    {
        $user = $this->user($email);
        $user->forgetTrustedDevices();
        $this->users->save($user);
    }

    /**
     * Uses a backup code of the account: true when it was one, which it is no longer.
     */
    public function checkBackupCode(string $userId, string $code): bool
    {
        return Uuid::isValid($userId) && $this->backupCodes->use(Uuid::fromString($userId), self::hash($code));
    }

    private function turnOff(User $user): void
    {
        $user->disableTotp();
        $this->users->save($user);
        $this->backupCodes->deleteAll($user->getId());
    }

    /**
     * @return list<string>
     */
    private function newBackupCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::BACKUP_CODES; ++$i) {
            $code = '';
            for ($j = 0; $j < 10; ++$j) {
                $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
            }
            $codes[] = substr($code, 0, 5).'-'.substr($code, 5);
        }
        $this->backupCodes->replace($user->getId(), array_map(self::hash(...), $codes));

        return $codes;
    }

    /**
     * A backup code as typed: whatever the case, spaces and dashes.
     */
    private static function hash(string $code): string
    {
        return hash('sha256', strtolower((string) preg_replace('/[\s-]+/', '', $code)));
    }

    private static function digits(string $code): string
    {
        return (string) preg_replace('/\D+/', '', $code);
    }

    private function totp(#[\SensitiveParameter] string $secret): TOTP
    {
        return TOTP::createFromSecret('' !== $secret ? $secret : throw InvalidUser::twoFactorSetupExpired(), $this->clock);
    }

    private function userWithPassword(string $email, #[\SensitiveParameter] string $password): User
    {
        $user = $this->user($email);
        // The try taken before the check: concurrent requests can't make more.
        if (!$this->passwordChangeLimiter->create($user->getEmail())->consume()->isAccepted()) {
            throw InvalidUser::tooManyTries();
        }
        if (!$this->hashers->getPasswordHasher(PasswordAuthenticatedUserInterface::class)->verify($user->getPasswordHash(), $password)) {
            throw InvalidUser::wrongPassword();
        }

        return $user;
    }

    private function user(string $email): User
    {
        return $this->users->findByEmail(User::normalizeEmail($email)) ?? throw InvalidUser::notFound($email);
    }
}
