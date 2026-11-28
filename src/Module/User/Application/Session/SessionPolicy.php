<?php

declare(strict_types=1);

namespace App\Module\User\Application\Session;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The rules of the sessions' registry (docs/access.md, "Your sessions"): the ids, until when a
 * session may still be in use, what is kept of its address, and whether an account has one session
 * at a time (SECURITY_SINGLE_SESSION).
 *
 * A session may be in use until its PHP session can expire (session.gc_maxlifetime after its last
 * request), or, signed in with "keep me signed in", until its cookie does.
 */
final class SessionPolicy
{
    /** The PHP default, when session.gc_maxlifetime gives nothing. */
    private const int DEFAULT_IDLE_SECONDS = 1440;

    /** The longest user agent kept. */
    private const int USER_AGENT_LENGTH = 255;

    public function __construct(
        #[Autowire(param: 'app.security.single_session')]
        private readonly bool $singleSession,
        #[Autowire(param: 'app.security.remember_me_lifetime')]
        private readonly int $rememberMeLifetime,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * One session per account: signing in signs the others out.
     */
    public function isSingleSession(): bool
    {
        return $this->singleSession;
    }

    public function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function rememberMeLifetime(): int
    {
        return $this->rememberMeLifetime;
    }

    /**
     * Until when a session used now may still be in use: its idle lifetime, or its cookie's.
     */
    public function activeUntil(bool $rememberMe = false): \DateTimeImmutable
    {
        $seconds = $rememberMe ? max($this->idleSeconds(), $this->rememberMeLifetime) : $this->idleSeconds();

        return $this->now()->modify(\sprintf('+%d seconds', $seconds));
    }

    /**
     * An IPv4 address to its /24, an IPv6 one to its /48: where the session was, not who.
     */
    public function truncateIp(?string $ip): ?string
    {
        return null === $ip || '' === $ip ? null : IpUtils::anonymize($ip, 1, 10);
    }

    public function truncateUserAgent(?string $userAgent): ?string
    {
        return null === $userAgent || '' === $userAgent ? null : mb_substr($userAgent, 0, self::USER_AGENT_LENGTH);
    }

    private function idleSeconds(): int
    {
        $seconds = (int) \ini_get('session.gc_maxlifetime');

        return $seconds > 0 ? $seconds : self::DEFAULT_IDLE_SECONDS;
    }
}
