<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Request::getPathInfo() is as the client wrote it, while the router and the firewall decode it:
 * "/%61pi/v1/me" is "/api/v1/me" to them. A path compared without decoding it first lets such a
 * request past the check.
 */
final class DecodedPathTest extends TestCase
{
    public function testThePathIsDecodedWhereverItIsRead(): void
    {
        $raw = [];
        foreach ((new Finder())->files()->in(\dirname(__DIR__, 3).'/src')->name('*.php') as $file) {
            $code = $file->getContents();
            if (substr_count($code, 'getPathInfo()') !== preg_match_all('/rawurldecode\(\$[\w>()-]+->getPathInfo\(\)\)/', $code)) {
                $raw[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $raw, 'Read it as rawurldecode($request->getPathInfo()).');
    }
}
