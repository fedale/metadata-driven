<?php

declare(strict_types=1);

namespace App\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * What the access log keeps of an address: the expression of docker/frankenphp/Caddyfile, which
 * means the same to PHP as to the web server.
 */
final class AccessLogTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        // As the application makes them (UserManager, PortalLinks, DbalWebhookTokens).
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $uuid = Uuid::v7()->toRfc4122();

        yield 'a query' => ['/o/deal?q=Rossi&fedaleForm%5Bname%5D=x', '/o/deal?*'];
        yield 'a password reset' => ['/password/reset/'.$token, '/password/reset/*'];
        yield 'an invitation, with a query' => ['/invitation/'.$token.'?_locale=it', '/invitation/*?*'];
        yield 'a portal sign-up' => ['/portal/client/register/'.$token, '/portal/client/register/*'];
        yield 'a webhook' => ['/hooks/'.$uuid.'/'.$token, '/hooks/'.$uuid.'/*'];
        yield 'an uploaded package' => ['/admin/packages/uploads/'.bin2hex(random_bytes(16)).'/discard', '/admin/packages/uploads/*/discard'];
        yield 'an encoded separator' => ['/password%2Freset%2F'.$token, '/password%2Freset%*'];
        // What the log is for: the record asked for, and the address as it was written.
        yield 'a record' => ['/o/deal/'.$uuid.'/edit', '/o/deal/'.$uuid.'/edit'];
        yield 'encoded letters' => ['/%61pi/v1/objects', '/%61pi/v1/objects'];
        yield 'an asset' => ['/assets/controllers/grid_view_editor_controller-Ab3dE_9.js', '/assets/controllers/grid_view_editor_controller-Ab3dE_9.js'];
    }

    #[DataProvider('addresses')]
    public function testKeepsTheAddressWithoutItsSecrets(string $address, string $kept): void
    {
        $caddyfile = (string) file_get_contents(\dirname(__DIR__, 3).'/docker/frankenphp/Caddyfile');
        if (1 !== preg_match('/^\s*request>uri regexp `([^`]+)` "([^"]*)"$/m', $caddyfile, $rule)) {
            self::fail('The access log no longer masks the addresses.');
        }

        self::assertSame($kept, preg_replace('~'.$rule[1].'~', $rule[2], $address));
    }
}
