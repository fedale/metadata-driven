<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Messaging;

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
}
