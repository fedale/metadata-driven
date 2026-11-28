<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Redis;

use App\Module\User\Application\Session\SessionRecord;
use App\Module\User\Application\Session\SessionRegistry;

/**
 * The sessions' registry in Redis (SECURITY_SESSION_REGISTRY=redis://…). Under the prefix:
 *
 * - `session:<id>`, a hash per session, its dates as Unix times; it expires on its own
 *   app.session.keep_days after the session ended, so Redis keeps nothing forever even without
 *   user:sessions:gc;
 * - `user:<user id>`, a sorted set of the account's sessions scored by their last request;
 * - `series:<series>`, the session of a "keep me signed in" token, expiring with it;
 * - `ends`, a sorted set of every session scored by when it ended (or will), read by purge().
 *
 * Revoking and touching are atomic per session (HSETNX, a script): of two requests revoking the same
 * session, one only gets its series back. A session expired by Redis may stay a member of its
 * account's set until the set is read.
 */
final class RedisSessionRegistry implements SessionRegistry
{
    // The two scripts below are run with Redis's EVAL: constant code, every value passed as an
    // argument (ARGV), never written into the script.
    private const string TOUCH = <<<'LUA'
        local key = KEYS[1]
        if redis.call('EXISTS', key) == 0 or redis.call('HEXISTS', key, 'revoked_at') == 1 then return 0 end
        local id, seen, active, keep, prefix = ARGV[1], tonumber(ARGV[2]), tonumber(ARGV[3]), tonumber(ARGV[4]), ARGV[5]
        if seen > tonumber(redis.call('HGET', key, 'last_seen_at')) then
            redis.call('HSET', key, 'last_seen_at', seen)
            redis.call('ZADD', prefix .. 'user:' .. redis.call('HGET', key, 'user_id'), seen, id)
        end
        if active > tonumber(redis.call('HGET', key, 'active_until')) then
            redis.call('HSET', key, 'active_until', active)
            redis.call('ZADD', prefix .. 'ends', active, id)
            redis.call('EXPIREAT', key, active + keep)
            local series = redis.call('HGET', key, 'remember_me_series')
            if series then redis.call('EXPIREAT', prefix .. 'series:' .. series, active + keep) end
        end
        return 1
        LUA;

    private const string REVOKE = <<<'LUA'
        local key = KEYS[1]
        if redis.call('EXISTS', key) == 0 or redis.call('HSETNX', key, 'revoked_at', ARGV[2]) == 0 then return false end
        local id, at, keep, prefix = ARGV[1], tonumber(ARGV[2]), tonumber(ARGV[3]), ARGV[4]
        local ended = math.min(at, tonumber(redis.call('HGET', key, 'active_until')))
        redis.call('ZADD', prefix .. 'ends', ended, id)
        redis.call('EXPIREAT', key, ended + keep)
        local series = redis.call('HGET', key, 'remember_me_series')
        if series then
            redis.call('EXPIREAT', prefix .. 'series:' .. series, ended + keep)
            return series
        end
        return ''
        LUA;

    public function __construct(
        private readonly \Redis $redis,
        /** How long a session is kept once ended, in seconds. */
        private readonly int $keepSeconds,
        private readonly string $prefix = 'md:',
    ) {
    }

    public function start(SessionRecord $session): void
    {
        $ended = self::endedAt($session);
        $fields = array_filter([
            'user_id' => $session->userId,
            'workspace_id' => $session->workspaceId,
            'created_at' => $session->createdAt->getTimestamp(),
            'last_seen_at' => $session->lastSeenAt->getTimestamp(),
            'active_until' => $session->activeUntil->getTimestamp(),
            'revoked_at' => $session->revokedAt?->getTimestamp(),
            'remember_me_series' => $session->rememberMeSeries,
            'ip' => $session->ip,
            'user_agent' => $session->userAgent,
        ], static fn (mixed $value): bool => null !== $value);

        $this->redis->multi();
        $this->redis->hMSet($this->sessionKey($session->id), $fields);
        $this->redis->expireAt($this->sessionKey($session->id), $ended + $this->keepSeconds);
        $this->redis->zAdd($this->userKey($session->userId), $session->lastSeenAt->getTimestamp(), $session->id);
        $this->redis->zAdd($this->prefix.'ends', $ended, $session->id);
        if (null !== $session->rememberMeSeries) {
            $this->redis->set($this->seriesKey($session->rememberMeSeries), $session->id, ['EXAT' => $ended + $this->keepSeconds]);
        }
        $this->redis->exec();
    }

    public function find(string $id): ?SessionRecord
    {
        $fields = $this->redis->hGetAll($this->sessionKey($id));

        return \is_array($fields) && [] !== $fields ? self::record($id, $fields) : null;
    }

    public function findByRememberMeSeries(string $series): ?SessionRecord
    {
        $id = $this->redis->get($this->seriesKey($series));
        $session = \is_string($id) ? $this->find($id) : null;

        return $session?->rememberMeSeries === $series ? $session : null;
    }

    public function attachRememberMe(string $id, string $series): void
    {
        $session = $this->find($id);
        if (null === $session) {
            return;
        }
        // A series belongs to one session: a record of before keeping it lets it go.
        $owner = $this->redis->get($this->seriesKey($series));
        if (\is_string($owner) && $owner !== $id) {
            $this->redis->hDel($this->sessionKey($owner), 'remember_me_series');
        }
        if (null !== $session->rememberMeSeries && $session->rememberMeSeries !== $series) {
            $this->redis->del($this->seriesKey($session->rememberMeSeries));
        }
        $this->redis->hSet($this->sessionKey($id), 'remember_me_series', $series);
        $this->redis->set($this->seriesKey($series), $id, ['EXAT' => self::endedAt($session) + $this->keepSeconds]);
    }

    public function touch(string $id, \DateTimeImmutable $seenAt, \DateTimeImmutable $activeUntil): void
    {
        $this->redis->eval(self::TOUCH, [
            $this->sessionKey($id),
            $id, $seenAt->getTimestamp(), $activeUntil->getTimestamp(), $this->keepSeconds, $this->prefix,
        ], 1);
    }

    public function activeFor(string $userId, \DateTimeImmutable $now): array
    {
        $active = [];
        foreach (self::ids($this->redis->zRange($this->userKey($userId), 0, -1)) as $id) {
            $session = $this->find($id);
            if (null === $session) {
                // Expired by Redis: out of the account's set too.
                $this->redis->zRem($this->userKey($userId), $id);
            } elseif ($session->isActiveAt($now)) {
                $active[] = $session;
            }
        }
        usort($active, static fn (SessionRecord $a, SessionRecord $b): int => [$b->lastSeenAt, $a->id] <=> [$a->lastSeenAt, $b->id]);

        return $active;
    }

    public function revoke(string $id, \DateTimeImmutable $at): array
    {
        $series = $this->redis->eval(self::REVOKE, [$this->sessionKey($id), $id, $at->getTimestamp(), $this->keepSeconds, $this->prefix], 1);

        return \is_string($series) && '' !== $series ? [$series] : [];
    }

    public function revokeAllExcept(string $userId, ?string $keepId, \DateTimeImmutable $at): array
    {
        return $this->revokeAmong($userId, static fn (SessionRecord $session): bool => $session->id !== $keepId, $at);
    }

    public function revokeInWorkspace(string $userId, string $workspaceId, \DateTimeImmutable $at): array
    {
        return $this->revokeAmong($userId, static fn (SessionRecord $session): bool => $session->workspaceId === $workspaceId, $at);
    }

    public function purge(\DateTimeImmutable $before): int
    {
        $purged = 0;
        foreach (self::ids($this->redis->zRangeByScore($this->prefix.'ends', '-inf', '('.$before->getTimestamp())) as $id) {
            $session = $this->find($id);
            if (null !== $session) {
                $this->redis->zRem($this->userKey($session->userId), $id);
                if (null !== $session->rememberMeSeries && $this->redis->get($this->seriesKey($session->rememberMeSeries)) === $id) {
                    $this->redis->del($this->seriesKey($session->rememberMeSeries));
                }
                $this->redis->del($this->sessionKey($id));
            }
            $this->redis->zRem($this->prefix.'ends', $id);
            ++$purged;
        }

        return $purged;
    }

    /**
     * @param \Closure(SessionRecord): bool $which
     *
     * @return list<string>
     */
    private function revokeAmong(string $userId, \Closure $which, \DateTimeImmutable $at): array
    {
        $series = [];
        foreach (self::ids($this->redis->zRange($this->userKey($userId), 0, -1)) as $id) {
            $session = $this->find($id);
            if (null !== $session && $which($session)) {
                $series = [...$series, ...$this->revoke($session->id, $at)];
            }
        }

        return $series;
    }

    /**
     * The members a sorted set's command returned (false, or the client itself in a pipeline: none).
     *
     * @return list<string>
     */
    private static function ids(mixed $result): array
    {
        return \is_array($result) ? array_values(array_filter($result, \is_string(...))) : [];
    }

    /**
     * When the session ended, or will: revoked, or past its lifetime.
     */
    private static function endedAt(SessionRecord $session): int
    {
        return min($session->revokedAt?->getTimestamp() ?? \PHP_INT_MAX, $session->activeUntil->getTimestamp());
    }

    private function sessionKey(string $id): string
    {
        return $this->prefix.'session:'.$id;
    }

    private function userKey(string $userId): string
    {
        return $this->prefix.'user:'.$userId;
    }

    private function seriesKey(string $series): string
    {
        return $this->prefix.'series:'.$series;
    }

    /**
     * @param array<mixed> $fields
     */
    private static function record(string $id, array $fields): SessionRecord
    {
        $text = static fn (string $name): ?string => isset($fields[$name]) && \is_string($fields[$name]) && '' !== $fields[$name] ? $fields[$name] : null;
        $date = static function (string $name) use ($text): ?\DateTimeImmutable {
            $value = $text($name);

            return null === $value ? null : (new \DateTimeImmutable('@'.$value))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        };

        return new SessionRecord(
            $id,
            $text('user_id') ?? throw new \UnexpectedValueException(\sprintf('The session "%s" has no user.', $id)),
            $text('workspace_id'),
            $date('created_at') ?? new \DateTimeImmutable('@0'),
            $date('last_seen_at') ?? new \DateTimeImmutable('@0'),
            $date('active_until') ?? new \DateTimeImmutable('@0'),
            $date('revoked_at'),
            $text('remember_me_series'),
            $text('ip'),
            $text('user_agent'),
        );
    }
}
