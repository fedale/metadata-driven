<?php

declare(strict_types=1);

namespace App\Module\User\Application\Passkey;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The options sent to the browser, kept in its session until the answer comes: five minutes, and
 * once (their challenge must not be answered twice). Making a passkey and signing in with one are
 * kept apart, and a passkey is made for the account that gave its password only.
 */
final class PendingCeremony
{
    private const int LIFETIME_SECONDS = 300;
    private const string SESSION_KEY = '_app_passkey_';
    private const string SIGN_IN = 'sign_in';
    private const string CREATION = 'creation';

    public static function storeSignIn(SessionInterface $session, string $options, \DateTimeImmutable $now): void
    {
        self::store($session, self::SIGN_IN, $options, '', $now);
    }

    public static function takeSignIn(SessionInterface $session, \DateTimeImmutable $now): ?string
    {
        return self::take($session, self::SIGN_IN, '', $now);
    }

    public static function storeCreation(SessionInterface $session, string $options, string $email, \DateTimeImmutable $now): void
    {
        self::store($session, self::CREATION, $options, $email, $now);
    }

    public static function takeCreation(SessionInterface $session, string $email, \DateTimeImmutable $now): ?string
    {
        return self::take($session, self::CREATION, $email, $now);
    }

    private static function store(SessionInterface $session, string $kind, string $options, string $email, \DateTimeImmutable $now): void
    {
        $session->set(self::SESSION_KEY.$kind, ['options' => $options, 'email' => $email, 'expires_at' => $now->getTimestamp() + self::LIFETIME_SECONDS]);
    }

    private static function take(SessionInterface $session, string $kind, string $email, \DateTimeImmutable $now): ?string
    {
        $stored = $session->remove(self::SESSION_KEY.$kind);
        if (!\is_array($stored) || !\is_string($stored['options'] ?? null) || !\is_int($stored['expires_at'] ?? null)
            || $stored['expires_at'] <= $now->getTimestamp() || $email !== ($stored['email'] ?? null)) {
            return null;
        }

        return $stored['options'];
    }
}
