<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Prints\Upgrade;

use Dibi\Connection;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Markdown\MarkdownProfile;
use Shipard\Core\Markdown\MarkdownRenderer;
use Shipard\Module\Core\Prints\Upgrade\PrintTextsMarkdownConversion;

/**
 * Převod textů na tiscích na Markdown (#192 D15). „Tabulka“ je pole řádků
 * a zápisy jdou švem `$executor` — test tak ověřuje i to, že druhý běh nad
 * převedenými řádky nic nezmění.
 */
class PrintTextsMarkdownConversionTest extends TestCase
{
    /** @var array<int, array{slot: string, text: string, text_format: ?string}> */
    private array $rows = [];

    /** @var list<array{0: string, 1: array<int, mixed>}> */
    private array $writes = [];

    private function conversion(): PrintTextsMarkdownConversion
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, string $table, string $slot): array {
            $this->assertSame('core_prints_texts', $table);
            $this->assertStringContainsString('[text_format] IS NULL', $sql);
            $found = [];
            foreach ($this->rows as $id => $row) {
                if ($row['text_format'] === null && $row['slot'] === $slot) {
                    $found[] = ['id' => $id, 'text' => $row['text']];
                }
            }
            return $found;
        });

        return new PrintTextsMarkdownConversion($db, function (string $sql, mixed ...$args): int {
            $this->writes[] = [$sql, $args];
            $this->assertSame('core_prints_texts', $args[0]);
            $affected = 0;
            foreach ($this->rows as $id => $row) {
                // Oba zápisy míří jen na nepřevedené řádky; první navíc na jedno id.
                if ($row['text_format'] !== null || (isset($args[2]) && $args[2] !== $id)) {
                    continue;
                }
                $this->rows[$id] = $args[1] + $row;
                $affected++;
            }
            return $affected;
        });
    }

    public function testEmailBodyBecomesMarkdownThatLooksTheSame(): void
    {
        $plain = "Dobrý den,\n\nfaktura *č. 1* je splatná:\n1. splátka do 14. 10.\n- zbytek později\n\n# S pozdravem";
        $this->rows = [3 => ['slot' => 'emailBody', 'text' => $plain, 'text_format' => null]];

        $this->assertSame(1, $this->conversion()->run());

        $this->assertSame('markdown', $this->rows[3]['text_format']);
        $this->assertNotSame($plain, $this->rows[3]['text']);

        // Žádný seznam, nadpis ani kurzíva — text vypadá jako dřív, řádek pod řádkem.
        $html = (new MarkdownRenderer())->toHtml($this->rows[3]['text'], MarkdownProfile::Email);
        foreach (['<ol', '<ul', '<h1', '<h2', '<em>'] as $tag) {
            $this->assertStringNotContainsString($tag, $html);
        }
        $words = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', $text));
        $this->assertSame($words($plain), $words(html_entity_decode(strip_tags($html))));
        $this->assertSame(2, substr_count($html, '<br />'));
        $this->assertSame(3, substr_count($html, '<p>'));
    }

    public function testTwigTagsStayCharacterForCharacter(): void
    {
        $text = "Faktura {{ data.document.number }} — {{ data.payment.amountToPay|money(data.payment.currency) }}.\n"
            . '{% if data.dates.due %}Splatnost: {{ data.dates.due|date }}{% endif %}{# pozn. *x* #}';
        $this->rows = [8 => ['slot' => 'emailBody', 'text' => $text, 'text_format' => null]];

        $this->conversion()->run();

        $converted = $this->rows[8]['text'];
        foreach ([
            '{{ data.document.number }}',
            '{{ data.payment.amountToPay|money(data.payment.currency) }}',
            '{% if data.dates.due %}',
            '{{ data.dates.due|date }}',
            '{% endif %}',
            '{# pozn. *x* #}',
        ] as $tag) {
            $this->assertStringContainsString($tag, $converted);
        }
        // Text kolem značek escapovaný je.
        $this->assertStringContainsString('Splatnost\\:', $converted);
        $this->assertStringEndsWith('}}\\.' . "\n" . '{% if data.dates.due %}Splatnost\\: {{ data.dates.due|date }}{% endif %}{# pozn. *x* #}', $converted);
    }

    public function testOtherSlotsOnlyGetTheFormat(): void
    {
        // Sloty stránky Markdown byly vždy, předmět zůstává prostým textem.
        $this->rows = [
            1 => ['slot' => 'footer', 'text' => 'Příští týden máme **dovolenou**.', 'text_format' => null],
            2 => ['slot' => 'emailSubject', 'text' => 'Faktura č. {{ data.document.number }} *', 'text_format' => null],
            3 => ['slot' => 'emailBody', 'text' => 'Dobrý den.', 'text_format' => null],
        ];

        $this->assertSame(1, $this->conversion()->run(), 'počítají se jen převedená těla e-mailu');

        $this->assertSame('Příští týden máme **dovolenou**.', $this->rows[1]['text']);
        $this->assertSame('Faktura č. {{ data.document.number }} *', $this->rows[2]['text']);
        $this->assertSame('Dobrý den\\.', $this->rows[3]['text']);
        $this->assertSame(['markdown', 'markdown', 'markdown'], array_column($this->rows, 'text_format'));
    }

    public function testSecondRunChangesNothing(): void
    {
        $this->rows = [
            3 => ['slot' => 'emailBody', 'text' => 'Cena: 1.210,50 Kč *', 'text_format' => null],
            4 => ['slot' => 'emailBody', 'text' => 'Už Markdown: **tučně**', 'text_format' => 'markdown'],
        ];

        $this->assertSame(1, $this->conversion()->run());
        $after = $this->rows;
        $this->assertSame('Už Markdown: **tučně**', $after[4]['text'], 'řádek s formátem se nepřevádí');

        // Druhý převod téhož textu by escapoval zpětná lomítka — řídí ho jen sloupec.
        $this->assertSame(0, $this->conversion()->run());
        $this->assertSame($after, $this->rows);
    }

    public function testWritesTouchOnlyRowsWithoutFormat(): void
    {
        $this->rows = [3 => ['slot' => 'emailBody', 'text' => 'x', 'text_format' => null]];

        $this->conversion()->run();

        $this->assertSame(
            [
                'UPDATE %n SET %a WHERE [id] = %i AND [text_format] IS NULL',
                'UPDATE %n SET %a WHERE [text_format] IS NULL',
            ],
            array_column($this->writes, 0),
        );
        $this->assertSame(['text' => 'x', 'text_format' => 'markdown'], $this->writes[0][1][1]);
        $this->assertSame(['text_format' => 'markdown'], $this->writes[1][1][1]);
    }
}
