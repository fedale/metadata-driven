<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Assistant;

use App\Module\Assistant\UI\AssistantMarkdown;
use PHPUnit\Framework\TestCase;

final class AssistantMarkdownTest extends TestCase
{
    public function testFormatsTheReply(): void
    {
        $html = (new AssistantMarkdown())->toHtml("**Apollo** is [open](https://example.com/p).\n\n| a | b |\n|---|---|\n| 1 | 2 |");

        self::assertStringContainsString('<strong>Apollo</strong>', $html);
        self::assertStringContainsString('<a href="https://example.com/p">open</a>', $html);
        self::assertStringContainsString('<table>', $html);
    }

    public function testAnImageIsItsTextNeverLoaded(): void
    {
        $html = (new AssistantMarkdown())->toHtml('See ![the *secret* chart](https://evil.example/x.png?d=secret "t") and ![](https://evil.example/y.png).');

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('evil.example', $html);
        self::assertStringContainsString('See the <em>secret</em> chart and .', $html);
    }

    public function testHtmlAndUnsafeLinksAreNotKept(): void
    {
        $html = (new AssistantMarkdown())->toHtml('<img src="https://evil.example/z.png"> [x](javascript:alert(1))');

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('javascript:', $html);
    }
}
