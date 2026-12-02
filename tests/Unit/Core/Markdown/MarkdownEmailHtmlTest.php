<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Markdown;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Markdown\MarkdownEmailHtml;

/**
 * HTML část e-mailu z Markdownu (#192 D10): celý dokument, vzhled inline
 * stylem na každém prvku — `<style>` a třídy poštovní klienti zahazují.
 */
class MarkdownEmailHtmlTest extends TestCase
{
    public function testDocumentWrapsContentWithFontAndCharset(): void
    {
        $html = MarkdownEmailHtml::document('Dobrý den, příloha č. 1.');

        $this->assertStringStartsWith('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div style="', $html);
        $this->assertStringEndsWith("</div></body></html>\n", $html);
        $this->assertStringContainsString("font-family: -apple-system, 'Segoe UI', Roboto, Arial, sans-serif", $html);
        $this->assertStringContainsString('font-size: 14px; line-height: 1.5; color: #0f172a', $html);
        // Diakritika zůstává znakem, ne entitou.
        $this->assertStringContainsString('<p style="margin: 0 0 12px">Dobrý den, příloha č. 1.</p>', $html);
        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('class=', $html);
    }

    public function testEveryStyledElementCarriesItsStyle(): void
    {
        $html = MarkdownEmailHtml::document(
            "## Nadpis\n\n### Menší\n\nText s [odkazem](https://example.com).\n\n"
            . "- první\n- druhý\n\n1. krok\n\n> citace\n\n| a | b |\n|---|---|\n| 1 | 2 |",
        );

        foreach (['h2', 'h3', 'p', 'a', 'ul', 'ol', 'li', 'blockquote', 'table', 'th', 'td'] as $tag) {
            $this->assertSame(
                0,
                preg_match('~<' . $tag . '(?![a-z0-9])(?![^>]*\sstyle=")[^>]*>~', $html),
                "<{$tag}> bez stylu",
            );
            $this->assertMatchesRegularExpression('~<' . $tag . '(?![a-z0-9])[^>]*\sstyle="~', $html);
        }
        $this->assertStringContainsString(
            '<a href="https://example.com" style="color: #005089; text-decoration: underline">odkazem</a>',
            $html,
        );
        $this->assertStringContainsString('border: 1px solid #cbd5e1; background-color: #f6f8fa', $html);
        $this->assertStringContainsString('border-left: 3px solid #cbd5e1; color: #5b6878', $html);
    }

    public function testCellAlignmentFromRendererWins(): void
    {
        $html = MarkdownEmailHtml::document("| Položka | Cena |\n| :-- | --: |\n| A | 10 |");

        // Styl z rendereru stojí za doplněným — při shodě vlastnosti vyhrává
        // (záhlaví má jinak `text-align: left`).
        $this->assertMatchesRegularExpression('~<th style="[^"]*text-align: left; vertical-align: top; text-align: right">Cena</th>~', $html);
        $this->assertMatchesRegularExpression('~<td style="[^"]*vertical-align: top; text-align: right">10</td>~', $html);
        $this->assertMatchesRegularExpression('~<td style="[^"]*vertical-align: top; text-align: left">A</td>~', $html);
    }

    public function testHtmlInInputStaysEscaped(): void
    {
        $html = MarkdownEmailHtml::document("<script>alert(1)</script>\n\n<b onclick=\"x()\">tučně</b> & [x](javascript:alert(1))");

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<b ', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&amp; x', $html);
    }

    public function testLineEndIsLineBreak(): void
    {
        $this->assertStringContainsString("S pozdravem<br>\nFirma s.r.o.", MarkdownEmailHtml::document("S pozdravem\nFirma s.r.o."));
    }

    public function testEmptyMarkdownGivesEmptyWrapper(): void
    {
        $this->assertMatchesRegularExpression('~<body><div style="[^"]+"></div></body>~', MarkdownEmailHtml::document(''));
    }
}
