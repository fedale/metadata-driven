<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Preference;

use App\Module\Preference\Infrastructure\SvgSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SvgSanitizerTest extends TestCase
{
    public function testALogoAsAnEditorExportsItStaysTheSame(): void
    {
        $logo = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 40 40" width="40" height="40">'
            .'<title>Acme</title><defs><style>.a{fill:url(#g)} @media (prefers-color-scheme:dark){.a{fill:#fff}}</style>'
            .'<linearGradient id="g" gradientUnits="userSpaceOnUse" x1="0" x2="40"><stop offset="0" stop-color="#f00"/><stop offset="1" stop-color="#00f"/></linearGradient>'
            .'<clipPath id="c"><rect width="40" height="40" rx="4"/></clipPath></defs>'
            .'<g clip-path="url(#c)"><path class="a" d="M0 0h40v40H0z" style="stroke:url(\'#g\');stroke-width:2"/><use xlink:href="#s" x="4"/></g>'
            .'<symbol id="s" viewBox="0 0 4 4"><circle cx="2" cy="2" r="2"/></symbol>'
            .'<image href="data:image/png;base64,iVBORw0KGgo=" width="4" height="4"/><text x="1" y="9" xml:space="preserve">A &amp; B</text></svg>';

        self::assertSame($logo, (new SvgSanitizer())->sanitize($logo));
    }

    public function testDropsWhatStandsAroundThePicture(): void
    {
        $svg = <<<'SVG'
            <?xml version="1.0" encoding="utf-8"?>
            <?xml-stylesheet href="https://evil.example/a.css"?>
            <!-- Generator: an editor -->
            <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">
            <svg xmlns="http://www.w3.org/2000/svg"><!-- a comment --><rect width="4"/></svg>
            SVG;

        self::assertSame('<svg xmlns="http://www.w3.org/2000/svg"><rect width="4"/></svg>', (new SvgSanitizer())->sanitize($svg));
    }

    #[DataProvider('dangers')]
    public function testLeavesNothingThatRunsOrLeadsOut(string $inside): void
    {
        $clean = (new SvgSanitizer())->sanitize('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:h="http://www.w3.org/1999/xhtml">'.$inside.'<rect width="4"/></svg>');

        self::assertNotNull($clean);
        self::assertStringContainsString('<rect width="4"/>', $clean);
        self::assertDoesNotMatchRegularExpression('/evil|alert|script/i', $clean);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangers(): iterable
    {
        yield 'a script' => ['<script>alert(1)</script>'];
        yield 'a script under another prefix' => ['<s:script xmlns:s="http://www.w3.org/2000/svg">alert(1)</s:script>'];
        yield 'a script of XHTML' => ['<h:script>alert(1)</h:script>'];
        yield 'an event handler' => ['<g onclick="alert(1)" onload="alert(1)"/>'];
        yield 'markup in it' => ['<foreignObject><h:iframe src="https://evil.example"/></foreignObject>'];
        yield 'a link' => ['<a xlink:href="javascript:alert(1)"><text>x</text></a>'];
        yield 'an animated link' => ['<set attributeName="href" to="javascript:alert(1)"/><animate values="javascript:alert(1)"/>'];
        yield 'a picture elsewhere' => ['<image href="https://evil.example/a.png"/><image xlink:href="//evil.example/a.png"/>'];
        yield 'an SVG embedded' => ['<image href="data:image/svg+xml;base64,ZXZpbA=="/><use href="data:image/svg+xml,evil#a"/>'];
        yield 'a use of another file' => ['<use href="https://evil.example/a.svg#a"/><use xlink:href="evil.svg#a"/>'];
        yield 'a paint elsewhere' => ['<g fill="url(https://evil.example/a.svg#a)" filter="url( \'//evil.example/#a\' )"/>'];
        yield 'a paint left open' => ['<g fill="url(//evil.example/a"/>'];
        yield 'an import' => ['<style>@import "https://evil.example/a.css";</style>'];
        yield 'an import in CDATA' => ['<style><![CDATA[@import/**/url(https://evil.example/a.css);]]></style>'];
        yield 'a font' => ['<style>@font-face{font-family:a;src:url(https://evil.example/a.woff)}</style>'];
        yield 'escaped letters' => ['<g style="fill:\75rl(https://evil.example/a)"/>'];
        yield 'a set of pictures' => ['<g style="mask:image-set(\'https://evil.example/a.png\' 1x)"/>'];
        yield 'a base address' => ['<g xml:base="https://evil.example/"/>'];
        yield 'a paint between two texts that look like a comment' => ['<style>a{content:"/*";fill:url(https://evil.example/a)}b{content:"*/"}</style>'];
        yield 'an import between two of them' => ['<style>@media x{a{content:"/*"}}@import "https://evil.example/a.css";a{content:"*/"}</style>'];
        yield 'the same in an attribute' => ['<g style="font-family:\'/*\';fill:url(https://evil.example/a);font:\'*/\'"/>'];
        yield 'a style split by an element' => ['<style>a{fill:u<g>x</g>rl(https://evil.example/a)}</style>'];
        yield 'a style split by an XML comment' => ['<style>a{fill:u<!-- x -->rl(https://evil.example/a)}</style>'];
        yield 'a style split by comments' => ['<g style="fill:url/**/(https://evil.example/a)"/>'];
    }

    public function testKeepsOneLevelOfCopies(): void
    {
        $clean = (new SvgSanitizer())->sanitize('<svg xmlns="http://www.w3.org/2000/svg"><rect id="a"/><g id="b"><use href="#a"/><use href="#a"/></g><g id="c"><use href="#b"/><use href="#b"/></g><use id="d" href="#d"/></svg>');

        self::assertSame('<svg xmlns="http://www.w3.org/2000/svg"><rect id="a"/><g id="b"><use href="#a"/><use href="#a"/></g><g id="c"/></svg>', $clean);
    }

    public function testAnIdWrittenInPercentsIsTheSame(): void
    {
        $clean = (new SvgSanitizer())->sanitize('<svg xmlns="http://www.w3.org/2000/svg"><rect id="a"/><g id="b"><use href="#%61"/></g><g id="c"><use href="#%62"/><use href="#%62"/></g></svg>');

        self::assertSame('<svg xmlns="http://www.w3.org/2000/svg"><rect id="a"/><g id="b"><use href="#%61"/></g><g id="c"/></svg>', $clean);
    }

    #[DataProvider('refused')]
    public function testRefusesWhatIsNoPicture(string $markup): void
    {
        self::assertNull((new SvgSanitizer())->sanitize($markup));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'nothing' => [''];
        yield 'a text' => ['<svg'];
        yield 'not well-formed' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>'];
        yield 'a page holding one' => ['<html xmlns="http://www.w3.org/1999/xhtml"><svg xmlns="http://www.w3.org/2000/svg"/></html>'];
        yield 'no namespace: no browser draws it' => ['<svg><rect/></svg>'];
        yield 'entities' => ['<!DOCTYPE svg [<!ENTITY a "aaaa"><!ENTITY b SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&b;</text></svg>'];
    }
}
