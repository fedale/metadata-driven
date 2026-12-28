<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Messaging;

use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\UI\MessageMarkdown;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessageMarkdownTest extends TestCase
{
    public function testMarkdownAndItsNewLinesAreShown(): void
    {
        self::assertSame("<p><strong>Hi</strong><br>\nyou</p>\n", new MessageMarkdown()->toHtml("**Hi**\nyou"));
    }

    #[DataProvider('hostileTexts')]
    public function testNothingRunsNorLoads(string $text): void
    {
        $html = new MessageMarkdown()->toHtml($text);

        self::assertDoesNotMatchRegularExpression('/<(script|img|iframe|svg)|href="(javascript|data|vbscript):/i', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileTexts(): iterable
    {
        yield 'a script' => ['<script>alert(1)</script>'];
        yield 'an element' => ['Hi <img src=x onerror=alert(1)>'];
        yield 'a javascript link' => ['[click](javascript:alert(1))'];
        yield 'a data link' => ['[click](data:text/html;base64,PHNjcmlwdD4=)'];
        yield 'an image elsewhere' => ['![seen](https://tracker.example/pixel.png)'];
    }

    public function testALinkElsewhereOpensApartAndTellsNothing(): void
    {
        $html = new MessageMarkdown()->toHtml('https://example.com/a');

        self::assertStringContainsString('href="https://example.com/a"', $html);
        self::assertStringContainsString('target="_blank"', $html);
        foreach (['nofollow', 'noopener', 'noreferrer'] as $rel) {
            self::assertStringContainsString($rel, $html);
        }
    }

    public function testAnExcerptIsPlainTextOnOneLine(): void
    {
        $markdown = new MessageMarkdown();

        self::assertSame('Hi you & <b>', $markdown->excerpt("**Hi**\n\nyou & <b>"));
        self::assertSame('abcdefghi…', $markdown->excerpt('abcdefghijklm', 10));
    }

    public function testAReferenceShowsWhatItNames(): void
    {
        $markdown = new MessageMarkdown();
        $id = '0192f0c1-0000-7000-8000-000000000001';
        $token = "@[object:$id]";
        $names = [$token => new Reference(ReferenceKind::Object, $id, 'Cars & <i>vans</i>', url: '/o/car')];

        self::assertSame("<p>See <a class=\"md-reference md-reference--object\" href=\"/o/car\">Cars &amp; &lt;i&gt;vans&lt;/i&gt;</a></p>\n", $markdown->toHtml("See $token", $names));
        self::assertSame('See Cars & <i>vans</i>', $markdown->excerpt("See $token", 120, $names));
        self::assertSame("<p><span class=\"md-reference md-reference--none\">Hidden</span></p>\n", $markdown->toHtml($token, [], 'Hidden'));
        // No link in a link.
        self::assertSame(1, substr_count($markdown->toHtml("[to $token](https://example.com)", $names), '<a '));
        // As it is written: in code, or malformed.
        self::assertStringContainsString("<code>$token</code>", $markdown->toHtml("`$token`", $names));
        self::assertStringNotContainsString('md-reference', $markdown->toHtml('@[object:1] @[OBJECT:'.$id.'] @[other:'.$id.']', $names));
        // Cut before it, not within it.
        self::assertStringNotContainsString('object:', $markdown->excerpt(str_repeat('a', 990).' '.$token, 2000, $names));
    }
}
