<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Preference;

use App\Module\Preference\Contract\PageStyle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The styles' blocks in app.css: every PageStyle but the standard one (the stylesheet's defaults)
 * has its block of tokens, and every colour of it has a light and a dark version, so a style
 * never leaves the dark theme (or the light one) unstyled.
 */
final class StyleSheetTest extends TestCase
{
    /**
     * @return iterable<string, array{PageStyle}>
     */
    public static function styles(): iterable
    {
        foreach (PageStyle::cases() as $style) {
            if (PageStyle::Standard !== $style) {
                yield $style->value => [$style];
            }
        }
    }

    #[DataProvider('styles')]
    public function testEveryStyleHasALightAndADarkPalette(PageStyle $style): void
    {
        $css = (string) file_get_contents(\dirname(__DIR__, 4).'/assets/styles/app.css');
        $selector = \sprintf(':root :is([data-gv-scope][data-md-style="%1$s"], [data-md-style="%1$s"] [data-gridview]) {', $style->value);
        $start = strpos($css, $selector);
        self::assertNotFalse($start, \sprintf('No block of tokens for the style "%s" in app.css.', $style->value));
        $block = substr($css, $start, (int) strpos($css, '}', $start) - $start);

        self::assertMatchesRegularExpression('/--md-font-sans:/', $block);
        preg_match_all('/^\s*(--gv-color-[a-z-]+):\s*(.+);$/m', $block, $colours, \PREG_SET_ORDER);
        self::assertNotEmpty($colours);
        foreach ($colours as [, $token, $value]) {
            self::assertStringStartsWith('light-dark(', $value, \sprintf('%s of the style "%s" has no dark version.', $token, $style->value));
        }
    }
}
