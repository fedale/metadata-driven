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
    /**
     * A loopback address, read strictly: http, one of the three hosts, a port or none, then the
     * path. No user info, no backslash: a browser and PHP's parse_url() would not agree on the
     * host of "http://evil.example\\@localhost/".
     */
    private const string LOOPBACK = '~^http://(localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?(/[^\s\\\\@#]*)?$~i';

    public const int MAX = 10;

    public static function isAcceptable(string $uri): bool
    {
        // No fragment, no backslash, no white space nor control character: nothing a browser
        // reads otherwise than parse_url() does.
        if (\strlen($uri) > 2000 || 1 !== preg_match('~^[a-z][a-z0-9+.-]*://[^\s\x00-\x1f\x7f\\\\#]+$~i', $uri)) {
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
        return 1 === preg_match(self::LOOPBACK, $uri);
    }

    /**
     * @param list<string> $allowed
     */
    public static function matches(array $allowed, string $uri): bool
    {
        if (\in_array($uri, $allowed, true)) {
            return true;
        }
        if (!self::isAcceptable($uri) || !self::isLoopback($uri)) {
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

    /** A loopback address without its port: what is compared of it. */
    private static function withoutPort(string $uri): string
    {
        // The scheme and the host lowercased, the path as it is.
        return (string) preg_replace_callback('~^(http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::\d{1,5})?~i', static fn (array $m): string => strtolower($m[1]), $uri);
    }
}
