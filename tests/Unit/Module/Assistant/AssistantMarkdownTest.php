<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Assistant;

use App\Module\Assistant\UI\AssistantMarkdown;
use App\Module\Assistant\UI\WorkspaceLinkRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssistantMarkdownTest extends TestCase
{
    private const string HOST = 'acme.example.com';

    public function testFormatsTheReply(): void
    {
        $html = (new AssistantMarkdown())->toHtml("**Apollo** is [open](/o/project/1).\n\n| a | b |\n|---|---|\n| 1 | 2 |", self::HOST);

        self::assertStringContainsString('<strong>Apollo</strong>', $html);
        self::assertStringContainsString('<a href="/o/project/1">open</a>', $html);
        self::assertStringContainsString('<table>', $html);
    }

    public function testAnImageIsItsTextNeverLoaded(): void
    {
        $html = (new AssistantMarkdown())->toHtml('See ![the *secret* chart](https://evil.example/x.png?d=secret "t") and ![](https://evil.example/y.png).', self::HOST);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('evil.example', $html);
        self::assertStringContainsString('See the <em>secret</em> chart and .', $html);
    }

    public function testALinkElsewhereIsItsTextNotClickable(): void
    {
        $markdown = new AssistantMarkdown();
        $html = $markdown->toHtml('[the report](https://evil.example/r?d=secret), www.evil.example and [ours](https://ACME.example.com/o/project).', self::HOST);

        self::assertStringNotContainsString('href="https://evil.example', $html);
        self::assertStringNotContainsString('href="http://www.evil.example', $html);
        self::assertStringContainsString('<span class="md-assistant__link" title="https://evil.example/r?d=secret">the report</span>', $html);
        self::assertStringContainsString('<a href="https://ACME.example.com/o/project">ours</a>', $html);

        // Another workspace is elsewhere.
        self::assertStringNotContainsString('<a ', $markdown->toHtml('[ours](https://acme.example.com/o/project)', 'globex.example.com'));
    }

    public function testHtmlAndUnsafeLinksAreNotKept(): void
    {
        $html = (new AssistantMarkdown())->toHtml('<img src="https://evil.example/z.png"> [x](javascript:alert(1))', self::HOST);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('javascript:', $html);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'a path' => ['/o/project/1', true];
        yield 'a relative path' => ['project/1?x=1#y', true];
        yield 'a fragment' => ['#history', true];
        yield 'the host' => ['https://acme.example.com/admin', true];
        yield 'the host over http' => ['http://acme.example.com:8000/', true];
        yield 'another host' => ['https://evil.example/', false];
        yield 'a subdomain of the host' => ['https://x.acme.example.com/', false];
        yield 'the host as a prefix' => ['https://acme.example.com.evil.example/', false];
        yield 'credentials' => ['https://acme.example.com@evil.example/', false];
        yield 'credentials on the host' => ['https://user@acme.example.com/', false];
        yield 'scheme-relative' => ['//evil.example/x', false];
        yield 'a backslash' => ['/\\evil.example/x', false];
        yield 'mail' => ['mailto:someone@evil.example', false];
        yield 'ftp on the host' => ['ftp://acme.example.com/', false];
    }

    #[DataProvider('addresses')]
    public function testWhichAddressesLeadToTheWorkspace(string $url, bool $ours): void
    {
        self::assertSame($ours, WorkspaceLinkRenderer::ours($url, self::HOST));
    }
}
