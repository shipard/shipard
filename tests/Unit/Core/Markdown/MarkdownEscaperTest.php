<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Markdown;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Markdown\MarkdownEscaper;
use Shipard\Core\Markdown\MarkdownProfile;
use Shipard\Core\Markdown\MarkdownRenderer;

/**
 * Hodnota z dokladu vložená do uživatelského textu nesmí být Markdown
 * (#90 D50) — a po zpracování Markdownem musí vyjít beze změny.
 */
class MarkdownEscaperTest extends TestCase
{
    private const NBSP = "\u{00A0}";

    private static function html(string $markdown): string
    {
        return (new MarkdownRenderer())->toHtml($markdown, MarkdownProfile::Print);
    }

    /** @return array<string, array{string}> */
    public static function values(): array
    {
        return [
            'zvýraznění'            => ['Firma *Hvězda* a __syn__'],
            'nadpis'                => ['# Akce'],
            'odkaz'                 => ['[klikni](https://example.com)'],
            'obrázek'               => ['![x](https://example.com/x.png)'],
            'kód'                   => ['`rm -rf`'],
            'HTML'                  => ['<b>tučně</b> & <script>alert(1)</script>'],
            'entita'                => ['&amp; &#42;'],
            'zpětné lomítko'        => ['C:\\data\\*.*'],
            'odrážka'               => ['- položka'],
            'plus'                  => ['+ položka'],
            'číslovaný seznam'      => ['1. první'],
            'citace'                => ['> citace'],
            'linka'                 => ['---'],
            'podtržený nadpis'      => ['==='],
            'tabulka'               => ['a | b'],
            'přeškrtnutí'           => ['~~zrušeno~~'],
            'adresa webu'           => ['https://example.com/a_b?x=1&y=2'],
            'e-mail'                => ['info@example.com'],
            'částka cs'             => ['1' . self::NBSP . '210,50' . self::NBSP . 'CZK'],
            'částka de'             => ['1.210,50 EUR'],
            'částka en'             => ['1,210.50'],
            'záporná částka'        => ['-500,00'],
            'datum cs'              => ['2.' . self::NBSP . '10.' . self::NBSP . '2026'],
            'datum cs s mezerami'   => ['2. 10. 2026'],
            'datum de'              => ['02.10.2026'],
            'procenta'              => ['21' . self::NBSP . '%'],
            'číslo dokladu'         => ['FV-2026/000123'],
            'závorky a uvozovky'    => ['Smlouva "A" (dodatek č. 2) {x} [y]'],
        ];
    }

    #[DataProvider('values')]
    public function testEscapedValueSurvivesMarkdownUnchanged(string $value): void
    {
        $html = self::html(MarkdownEscaper::escape($value));

        $this->assertSame('<p>' . htmlspecialchars($value, ENT_NOQUOTES) . '</p>', str_replace('&quot;', '"', $html));
    }

    public function testLineBreaksOfValueBecomeHardBreaks(): void
    {
        $html = self::html(MarkdownEscaper::escape("Dlouhá 1\r\n    760 01 Zlín\n\n# ne nadpis"));

        // Odsazený řádek není blok kódu, prázdný řádek dělí odstavce, `#` je text.
        $this->assertSame("<p>Dlouhá 1<br />\n760 01 Zlín</p>\n<p># ne nadpis</p>", $html);
    }

    public function testValueInsideUserMarkdownKeepsSurroundingFormatting(): void
    {
        $markdown = 'Děkujeme, **' . MarkdownEscaper::escape('Firma *Hvězda* s.r.o.') . '**, za úhradu.';

        $this->assertSame(
            '<p>Děkujeme, <strong>Firma *Hvězda* s.r.o.</strong>, za úhradu.</p>',
            self::html($markdown),
        );
    }

    public function testValueAtLineStartCannotStartAList(): void
    {
        // Datum na začátku řádku by bez escapování začalo číslovaný seznam.
        $html = self::html(MarkdownEscaper::escape('2. 10. 2026') . ' je splatnost.');

        $this->assertSame('<p>2. 10. 2026 je splatnost.</p>', $html);
    }

    #[DataProvider('values')]
    public function testUnescapeGivesTheValueBack(string $value): void
    {
        $this->assertSame($value, MarkdownEscaper::unescape(MarkdownEscaper::escape($value)));
    }

    public function testUnescapeKeepsFormattingAndOtherBackslashes(): void
    {
        // Značky, které napsal uživatel, zůstávají; lomítko před písmenem také.
        $this->assertSame(
            'Dobrý den, **tučně** a [web](https://example.com), 14. 10. 2026, \\a',
            MarkdownEscaper::unescape('Dobrý den\\, **tučně** a [web](https://example.com), 14\\. 10\\. 2026, \\a'),
        );
        $this->assertSame('C:\\data', MarkdownEscaper::unescape('C\\:\\\\data'));
    }

    /** @return array<string, array{string}> */
    public static function plainTexts(): array
    {
        return [
            'zvýraznění'         => ['Sleva *jen dnes* a __navždy__'],
            'číslovaný seznam'   => ['1. první krok'],
            'odrážka'            => ['- položka'],
            'nadpis'             => ['# Akce'],
            'svislá čára'        => ['a | b'],
            'HTML'               => ['<b>tučně</b> & spol.'],
            'odkaz'              => ['[klikni](https://example.com)'],
            'složené závorky'    => ['{{ a * b }}'],
        ];
    }

    #[DataProvider('plainTexts')]
    public function testPlainTextRendersUnchanged(string $text): void
    {
        $html = self::html(MarkdownEscaper::fromPlainText($text, keepTwigTags: false));

        $this->assertSame('<p>' . htmlspecialchars($text, ENT_NOQUOTES) . '</p>', $html);
    }

    public function testPlainTextKeepsLinesAndParagraphs(): void
    {
        $markdown = MarkdownEscaper::fromPlainText(
            "  Dobrý den,\r\nposíláme fakturu.  \n    - odsazený řádek\n\n\nS pozdravem\n",
            keepTwigTags: false,
        );

        // Konec řádku zůstává koncem řádku (D4), ne tvrdým zalomením se dvěma
        // mezerami; mezery kolem konců řádků mizí — odsazení by dalo blok kódu.
        $this->assertSame("Dobrý den\\,\nposíláme fakturu\\.\n\\- odsazený řádek\n\n\nS pozdravem\n", $markdown);
        $this->assertSame(
            "<p>Dobrý den,<br />\nposíláme fakturu.<br />\n- odsazený řádek</p>\n<p>S pozdravem</p>",
            self::html($markdown),
        );
    }

    public function testPlainTextKeepsTwigTagsUntouched(): void
    {
        $text = "Částka: {{ data.total * 2|money }} *Kč*\n"
            . "{% if data.note %}Pozn.: {{ data.note }}{% endif %}\n"
            . "{# interní: a_b | c #}\n"
            . "{{ data.partner.name\n   |default('—') }}";

        $this->assertSame(
            "Částka\\: {{ data.total * 2|money }} \\*Kč\\*\n"
            . "{% if data.note %}Pozn\\.\\: {{ data.note }}{% endif %}\n"
            . "{# interní: a_b | c #}\n"
            . "{{ data.partner.name\n   |default('—') }}",
            MarkdownEscaper::fromPlainText($text, keepTwigTags: true),
        );
        // Bez režimu šablony jsou složené závorky obyčejný text.
        $this->assertSame('\\{\\{ a \\* b \\}\\}', MarkdownEscaper::fromPlainText('{{ a * b }}', keepTwigTags: false));
    }

    public function testPlainTextConversionIsNotIdempotent(): void
    {
        // Výsledek je Markdown — druhý převod by escapoval zpětná lomítka.
        // Kdo převádí uložená data, řídí se značkou, ne obsahem (#192 D15).
        $once = MarkdownEscaper::fromPlainText('1. krok', keepTwigTags: true);

        $this->assertNotSame($once, MarkdownEscaper::fromPlainText($once, keepTwigTags: true));
    }
}
