<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Api\OAuth;

use App\Module\Api\Domain\OAuth\RedirectUris;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedirectUrisTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function uris(): iterable
    {
        yield 'https' => ['https://claude.ai/api/mcp/auth_callback', true];
        yield 'loopback localhost' => ['http://localhost:3118/callback', true];
        yield 'loopback ipv4' => ['http://127.0.0.1/callback', true];
        yield 'loopback ipv6' => ['http://[::1]:8080/callback', true];
        yield 'http elsewhere' => ['http://app.example/callback', false];
        yield 'a fragment' => ['https://app.example/callback#x', false];
        yield 'credentials' => ['https://user:pass@app.example/callback', false];
        yield 'a custom scheme' => ['myapp://callback', false];
        yield 'no scheme' => ['app.example/callback', false];
    }

    #[DataProvider('uris')]
    public function testAcceptable(string $uri, bool $acceptable): void
    {
        self::assertSame($acceptable, RedirectUris::isAcceptable($uri));
    }

    public function testALoopbackMatchesOnAnyPort(): void
    {
        $allowed = ['http://localhost:3118/callback', 'https://app.example/callback'];
        self::assertTrue(RedirectUris::matches($allowed, 'http://localhost:54321/callback'));
        self::assertTrue(RedirectUris::matches($allowed, 'http://localhost/callback'));
        self::assertTrue(RedirectUris::matches($allowed, 'https://app.example/callback'));
        self::assertFalse(RedirectUris::matches($allowed, 'http://localhost:54321/other'));
        self::assertFalse(RedirectUris::matches($allowed, 'http://127.0.0.1:54321/callback'));
        self::assertFalse(RedirectUris::matches($allowed, 'https://app.example:8443/callback'));
        self::assertFalse(RedirectUris::matches($allowed, 'https://app.example/callback?x=1'));
    }

    public function testParse(): void
    {
        self::assertSame(['https://a.example/cb'], RedirectUris::parse(['https://a.example/cb', 'https://a.example/cb']));
        self::assertNull(RedirectUris::parse([]));
        self::assertNull(RedirectUris::parse('https://a.example/cb'));
        self::assertNull(RedirectUris::parse(['https://a.example/cb', 42]));
        self::assertNull(RedirectUris::parse(['http://a.example/cb']));
        self::assertNull(RedirectUris::parse(array_fill(0, RedirectUris::MAX + 1, 'https://a.example/cb')));
    }
}
