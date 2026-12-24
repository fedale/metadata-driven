<?php

declare(strict_types=1);

namespace App\Module\User\Application\Session;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * A sign-in waiting for its confirmation (one session per account): the password, or the passkey,
 * was right, but the account has a session in use elsewhere. Kept in the session of the browser
 * that gave it, for two minutes: confirming (POST /login/takeover) signs in as that account without
 * asking the password again. A passkey's sign-in stays one: no second factor after it.
 */
final readonly class PendingTakeover
{
    public const int LIFETIME_SECONDS = 120;
    private const string SESSION_KEY = '_app_session_takeover';

    public function __construct(
        public string $email,
        public bool $rememberMe,
        public int $expiresAt,
        public bool $passkey = false,
    ) {
    }

    public function store(SessionInterface $session): void
    {
        $session->set(self::SESSION_KEY, ['email' => $this->email, 'remember_me' => $this->rememberMe, 'expires_at' => $this->expiresAt, 'passkey' => $this->passkey]);
    }

    /**
     * The sign-in waiting in the session, if it has not expired; it stays there.
     */
    public static function peek(SessionInterface $session, \DateTimeImmutable $now): ?self
    {
        $stored = $session->get(self::SESSION_KEY);
        if (!\is_array($stored) || !\is_string($stored['email'] ?? null) || !\is_int($stored['expires_at'] ?? null)
            || $stored['expires_at'] <= $now->getTimestamp()) {
            return null;
        }

        return new self($stored['email'], true === ($stored['remember_me'] ?? false), $stored['expires_at'], true === ($stored['passkey'] ?? false));
    }

    /**
     * Drops the sign-in waiting in the session: cancelled, or left behind (the login page shown
     * again without asking), so that the browser can no longer confirm it without the password.
     */
    public static function forget(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
    }

    /**
     * The sign-in waiting in the session, if it has not expired; removed either way: a
     * confirmation is used once.
     */
    public static function take(SessionInterface $session, \DateTimeImmutable $now): ?self
    {
        $pending = self::peek($session, $now);
        $session->remove(self::SESSION_KEY);

        return $pending;
    }
}
