<?php

declare(strict_types=1);

namespace App\Module\User\Application\SingleSession;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One session per account (SECURITY_SINGLE_SESSION, docs/access.md): whether it applies, the stamps,
 * and until when a session may still be in use.
 *
 * A session may be in use until its PHP session can expire (session.gc_maxlifetime after its last
 * request), or, signed in with "keep me signed in", until its cookie does. Signing in elsewhere
 * before then asks for a confirmation: it would sign that session out.
 */
final class SingleSessionPolicy
{
    /** The PHP default, when session.gc_maxlifetime gives nothing. */
    private const int DEFAULT_IDLE_SECONDS = 1440;

    public function __construct(
        #[Autowire(param: 'app.security.single_session')]
        private readonly bool $enabled,
        #[Autowire(param: 'app.security.remember_me_lifetime')]
        private readonly int $rememberMeLifetime,
        private readonly ClockInterface $clock,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function newStamp(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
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
     * Whether the account's current session (its stamp, until when it may be in use) is.
     */
    public function isInUse(?string $stamp, ?\DateTimeImmutable $activeUntil): bool
    {
        return null !== $stamp && '' !== $stamp && null !== $activeUntil && $activeUntil > $this->now();
    }

    private function idleSeconds(): int
    {
        $seconds = (int) \ini_get('session.gc_maxlifetime');

        return $seconds > 0 ? $seconds : self::DEFAULT_IDLE_SECONDS;
    }
}
