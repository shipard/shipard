<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Markdown;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Markdown\MarkdownProfile;
use Shipard\Core\Markdown\MarkdownRenderer;

/**
 * Markdown → HTML na serveru (#90 D50, #192 D6). Výstup jde do šablony tisku
 * přes `|raw` a do HTML části e-mailu, takže nesmí propustit HTML, obrázek
 * ani nebezpečný odkaz — v žádném profilu.
 */
class MarkdownRendererTest extends TestCase
{
    private static function html(string $markdown, MarkdownProfile $profile = MarkdownProfile::Print): string
    {
        return (new MarkdownRenderer())->toHtml($markdown, $profile);
    }

    /** @return array<string, array{MarkdownProfile}> */
    public static function profiles(): array
    {
        return ['tisk' => [MarkdownProfile::Print], 'e-mail' => [MarkdownProfile::Email]];
    }

    public function testBasicFormatting(): void
    {
        $this->assertSame(
            '<p>Příští týden máme <strong>dovolenou</strong> a <em>zavřeno</em>.</p>',
            self::html('Příští týden máme **dovolenou** a *zavřeno*.'),
        );
        $this->assertSame("<ul>\n<li>první</li>\n<li>druhý</li>\n</ul>", self::html("- první\n- druhý"));
        $this->assertSame("<ol>\n<li>první</li>\n<li>druhý</li>\n</ol>", self::html("1. první\n2. druhý"));
        $this->assertSame("<p>jeden</p>\n<p>druhý</p>", self::html("jeden\n\ndruhý"));
        $this->assertSame('<p><del>zrušeno</del></p>', self::html('~~zrušeno~~'));
    }

    /** @return array<string, array{string}> */
    public static function htmlInput(): array
    {
        return [
            'inline tag'  => ['Text <b>tučně</b>'],
            'skript'      => ['<script>alert(1)</script>'],
            'blok'        => ["<div onclick=\"x()\">\nblok\n</div>"],
            'obrázek tag' => ['<img src="https://example.com/x.png" onerror="x()">'],
            'iframe'      => ['<iframe src="https://example.com"></iframe>'],
            'komentář'    => ['<!-- komentář -->'],
            'styl'        => ['<style>body { display: none }</style>'],
        ];
    }

    #[DataProvider('htmlInput')]
    public function testHtmlInputIsEscapedNeverPassedThrough(string $markdown): void
    {
        foreach (MarkdownProfile::cases() as $profile) {
            $html = self::html($markdown, $profile);

            $this->assertDoesNotMatchRegularExpression('#<(b|script|div|img|iframe|style|!--)#i', $html);
            $this->assertStringContainsString('&lt;', $html);
        }
    }

    #[DataProvider('profiles')]
    public function testImageIsReplacedByItsAltText(MarkdownProfile $profile): void
    {
        $this->assertSame(
            '<p>Logo: naše logo</p>',
            self::html('Logo: ![naše logo](https://example.com/logo.png)', $profile),
        );
        // Ani `data:` adresa — tu by volba allow_unsafe_links propustila.
        $this->assertSame('<p>pixel</p>', self::html('![pixel](data:image/png;base64,AAAA)', $profile));
        $this->assertStringNotContainsString('<img', self::html('![a](x.png) ![b](y.png "titulek")', $profile));
    }

    public function testPrintLinkIsTextWithAddress(): void
    {
        $this->assertSame(
            '<p>Více na webu (https://example.com/akce?a=1&amp;b=2).</p>',
            self::html('Více na [webu](https://example.com/akce?a=1&b=2).'),
        );
        // Adresa shodná s textem se neopakuje (automatický odkaz, e-mail).
        $this->assertSame('<p>Web: https://example.com</p>', self::html('Web: https://example.com'));
        $this->assertSame('<p>Web: https://example.com</p>', self::html('Web: <https://example.com>'));
        $this->assertSame('<p>Pište na info@example.com</p>', self::html('Pište na <info@example.com>'));
        $this->assertSame('<p>Pište nám (info@example.com)</p>', self::html('[Pište nám](mailto:info@example.com)'));
        $this->assertStringNotContainsString('<a', self::html('[a](https://example.com) https://example.org'));
    }

    /** @return array<string, array{string}> */
    public static function unsafeLinks(): array
    {
        return [
            'javascript' => ['[klikni](javascript:alert(1))'],
            'vbscript'   => ['[klikni](vbscript:msgbox(1))'],
            'data'       => ['[klikni](data:text/html;base64,PHNjcmlwdD4=)'],
            'file'       => ['[klikni](file:///etc/passwd)'],
        ];
    }

    #[DataProvider('unsafeLinks')]
    public function testUnsafeLinkAddressIsNotPrinted(string $markdown): void
    {
        $this->assertSame('<p>klikni</p>', self::html($markdown, MarkdownProfile::Print));
        $this->assertSame('<p>klikni</p>', self::html($markdown, MarkdownProfile::Email));
    }

    public function testEmailLinkIsAnchorOnlyForWebAndMail(): void
    {
        $email = static fn (string $markdown): string => self::html($markdown, MarkdownProfile::Email);

        $this->assertSame(
            '<p>Více na <a href="https://example.com/akce?a=1&amp;b=2">webu</a>.</p>',
            $email('Více na [webu](https://example.com/akce?a=1&b=2).'),
        );
        $this->assertSame('<p><a href="http://example.com">web</a></p>', $email('[web](http://example.com)'));
        $this->assertSame(
            '<p><a href="mailto:info@example.com">Pište nám</a></p>',
            $email('[Pište nám](mailto:info@example.com)'),
        );
        // Automatické odkazy jdou stejnou cestou.
        $this->assertSame(
            '<p>Web: <a href="https://example.com">https://example.com</a></p>',
            $email('Web: https://example.com'),
        );
        $this->assertSame(
            '<p><a href="mailto:info@example.com">info@example.com</a></p>',
            $email('<info@example.com>'),
        );
        // Jiné schéma ani relativní adresa odkaz nedostane — zůstane text.
        $this->assertSame('<p>soubor</p>', $email('[soubor](ftp://example.com/a.zip)'));
        $this->assertSame('<p>stránka</p>', $email('[stránka](/interni/stranka)'));
        $this->assertSame('<p>volat</p>', $email('[volat](tel:+420123456789)'));
        // Titulek odkazu se nevypisuje — atribut navíc, který nic nenese.
        $this->assertSame('<p><a href="https://example.com">a</a></p>', $email('[a](https://example.com "titulek")'));
    }

    public function testSingleLineEndIsLineBreak(): void
    {
        // D4: jeden konec řádku je nový řádek, stejně jako tvrdé zalomení.
        $this->assertSame(
            "<p>první<br />\ndruhý<br />\ntřetí</p>\n<p>odstavec</p>",
            self::html("první\ndruhý  \ntřetí\n\nodstavec"),
        );
    }

    #[DataProvider('profiles')]
    public function testTableWithColumnAlignment(MarkdownProfile $profile): void
    {
        $html = self::html(
            "| Položka | Cena |  Ks | Pozn. |\n| :------ | :--: | --: | ----- |\n| A \\| B  | 10   |   2 | x     |",
            $profile,
        );

        $this->assertStringContainsString("<thead>\n<tr>\n<th style=\"text-align: left\">Položka</th>", $html);
        $this->assertStringContainsString('<th style="text-align: center">Cena</th>', $html);
        $this->assertStringContainsString('<th style="text-align: right">Ks</th>', $html);
        // Sloupec bez zarovnání styl nemá; zarovnání nejde atributem `align`.
        $this->assertStringContainsString('<th>Pozn.</th>', $html);
        $this->assertStringNotContainsString('align=', $html);
        // Escapovaná svislá čára je text buňky, ne další sloupec.
        $this->assertStringContainsString('<td style="text-align: left">A | B</td>', $html);
        $this->assertSame(4, substr_count($html, '<td'));
    }

    public function testTableCellHoldsInlineFormattingOnly(): void
    {
        $html = self::html("| a | b |\n|---|---|\n| **tučně** | <b>x</b> |");

        $this->assertStringContainsString('<td><strong>tučně</strong></td>', $html);
        $this->assertStringContainsString('<td>&lt;b&gt;x&lt;/b&gt;</td>', $html);
    }

    public function testTaskListsAreNotSupported(): void
    {
        $this->assertStringNotContainsString('<input', self::html('- [x] hotovo'));
    }

    public function testEmptyTextGivesEmptyHtml(): void
    {
        $this->assertSame('', self::html(" \n "));
        $this->assertSame('', self::html('', MarkdownProfile::Email));
    }
}
