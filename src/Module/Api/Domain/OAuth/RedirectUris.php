<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * Where an authorization server may send a member back: an https address, or an http one on the
 * member's own machine (RFC 8252's loopback, a native application such as Claude Code), whose
 * port changes every time and is not compared.
 */
final class RedirectUris
{
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    public const int MAX = 10;

    public static function isAcceptable(string $uri): bool
    {
        if (\strlen($uri) > 2000 || 1 !== preg_match('~^[a-z][a-z0-9+.-]*://~i', $uri) || str_contains($uri, '#')) {
            return false;
        }
        $parts = parse_url($uri);
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return 'https' === strtolower($parts['scheme']) || self::isLoopback($uri);
    }

    public static function isLoopback(string $uri): bool
    {
        $parts = parse_url($uri);

        return false !== $parts && 'http' === strtolower($parts['scheme'] ?? '') && \in_array(strtolower($parts['host'] ?? ''), self::LOOPBACK_HOSTS, true);
    }

    /**
     * @param list<string> $allowed
     */
    public static function matches(array $allowed, string $uri): bool
    {
        if (\in_array($uri, $allowed, true)) {
            return true;
        }
        if (!self::isLoopback($uri)) {
            return false;
        }
        $given = self::withoutPort($uri);
        foreach ($allowed as $candidate) {
            if (self::isLoopback($candidate) && self::withoutPort($candidate) === $given) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $uris as a client sends them
     *
     * @return list<string>|null null: not a list of acceptable addresses
     */
    public static function parse(mixed $uris): ?array
    {
        if (!\is_array($uris) || [] === $uris || \count($uris) > self::MAX || !array_is_list($uris)) {
            return null;
        }
        foreach ($uris as $uri) {
            if (!\is_string($uri) || !self::isAcceptable($uri)) {
                return null;
            }
        }

        /* @var list<string> $uris */
        return array_values(array_unique($uris));
    }

    private static function withoutPort(string $uri): string
    {
        $parts = parse_url($uri);
        if (false === $parts) {
            return $uri;
        }

        return strtolower(($parts['scheme'] ?? '').'://'.($parts['host'] ?? '')).($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
