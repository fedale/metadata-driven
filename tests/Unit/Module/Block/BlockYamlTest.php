<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Block;

use App\Module\Block\Application\BlockMarkdown;
use App\Module\Block\Application\BlockYaml;
use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\BlockType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlockYamlTest extends TestCase
{
    public function testReadsAMenu(): void
    {
        $definition = BlockYaml::definition(<<<'YAML'
            type: menu
            label: Sales
            visible_to: [ROLE_SALES]
            folds: true
            items:
              - { view: deal.won, label: Won, visible_to: [admin.members] }
              - { url: 'https://example.com/help?a=1#top', label: Help }
            YAML);

        self::assertSame(BlockType::Menu, $definition->type);
        self::assertSame(['ROLE_SALES'], $definition->visibleTo);
        self::assertTrue($definition->folds);
        self::assertSame([TargetKind::View, 'deal.won', 'Won', ['admin.members']], [$definition->items[0]->kind, $definition->items[0]->target, $definition->items[0]->label, $definition->items[0]->visibleTo]);
        self::assertSame(TargetKind::Url, $definition->items[1]->kind);
    }

    #[DataProvider('mistakes')]
    public function testTellsWhereAMistakeIs(string $source, string $problem): void
    {
        try {
            BlockYaml::definition($source);
            self::fail('Refused.');
        } catch (InvalidBlock $e) {
            self::assertStringContainsString($problem, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mistakes(): iterable
    {
        $menu = "type: menu\nlabel: A\nitems:\n";
        yield 'no YAML' => ['a: [', "can't be read"];
        yield 'nothing' => ['', '"type" is one of: menu, text'];
        yield 'another type' => ["type: html\nlabel: A\n", '"type" is one of: menu, text'];
        yield 'no label' => ["type: text\ntext: A\n", 'label must be a text'];
        yield 'a key of the other type' => ["type: text\nlabel: A\ntext: A\nitems: []\n", 'items: there is no such key'];
        yield 'no items' => ["type: menu\nlabel: A\nitems: []\n", '"items" must be a list'];
        yield 'opens nothing' => [$menu."  - { label: A }\n", 'items.1 must open one thing'];
        yield 'opens two things' => [$menu."  - { object: a, form: b }\n", 'items.1 must open one thing'];
        yield 'twice the same' => [$menu."  - { object: a }\n  - { object: a, label: B }\n", 'items.2 opens the same'];
        yield 'an address without a label' => [$menu."  - { url: 'https://example.com' }\n", 'items.1.label must be a text'];
        yield 'a script as an address' => [$menu."  - { url: 'javascript:alert(1)', label: A }\n", 'items.1.url must be a whole address'];
        yield 'an address not encrypted' => [$menu."  - { url: 'http://example.com', label: A }\n", 'items.1.url must be a whole address'];
        yield 'visible to nobody' => ["type: text\nlabel: A\ntext: A\nvisible_to: []\n", 'visible_to must be a list'];
    }

    public function testATextRunsNoScript(): void
    {
        $html = (new BlockMarkdown())->toHtml("**Hi** <script>alert(1)</script> [a](javascript:alert(1)) [b](https://example.com)\n\n<img src=x onerror=alert(1)>");

        self::assertStringContainsString('<strong>Hi</strong>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('href="javascript', $html);
        self::assertStringContainsString('href="https://example.com"', $html);
    }
}
