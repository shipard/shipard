<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Prints;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Core\Prints\PrintTextsViewer;

class PrintTextsViewerTest extends TestCase
{
    use PrintTextConfigFixture;

    /** @param ?array<string, mixed> $record Záznam, který vrátí načtení detailu. */
    private function viewer(?array $record = null): PrintTextsViewer
    {
        $db = $this->createStub(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn($record);
        $viewer = new PrintTextsViewer($db, 'core_prints_texts');
        // Katalog textů vieweru v češtině — bez něj viewer vrací anglický fallback.
        $viewer->setConfig($this->config([
            'core.prints.viewerDetailLabels' => ['texts' => [
                'validToday'             => ['name' => 'Platí dnes'],
                'selectedTypesAndSeries' => ['name' => 'jen vybrané typy a řady'],
                'allPrints'              => ['name' => 'Všechny tisky'],
            ]],
        ]));
        return $viewer;
    }

    /** @return array<string, array{array<string, mixed>, string, bool}> */
    public static function validity(): array
    {
        $week = ['docState' => 40, 'valid_from' => '2026-10-05', 'valid_to' => '2026-10-11'];
        return [
            'den před platností'       => [$week, '2026-10-04', false],
            'první den platnosti'      => [$week, '2026-10-05', true],
            'poslední den platnosti'   => [$week, '2026-10-11', true],
            'den po platnosti'         => [$week, '2026-10-12', false],
            'bez omezení'              => [['docState' => 40, 'valid_from' => null, 'valid_to' => null], '2026-10-05', true],
            'jen od'                   => [['docState' => 40, 'valid_from' => '2026-10-05', 'valid_to' => null], '2030-01-01', true],
            'jen do'                   => [['docState' => 40, 'valid_from' => null, 'valid_to' => '2026-10-05'], '2026-10-06', false],
            'koncept neplatí'          => [['docState' => 10] + $week, '2026-10-06', false],
            'v opravě neplatí'         => [['docState' => 80] + $week, '2026-10-06', false],
            'v archivu neplatí'        => [['docState' => 70] + $week, '2026-10-06', false],
            'datum z databáze (objekt)' => [
                ['docState' => 40, 'valid_from' => new \DateTimeImmutable('2026-10-05'), 'valid_to' => new \DateTimeImmutable('2026-10-05')],
                '2026-10-05',
                true,
            ],
        ];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('validity')]
    public function testAppliesOnCountsBothEndsOfValidityAndOnlyConfirmedTexts(array $row, string $day, bool $expected): void
    {
        $this->assertSame($expected, PrintTextsViewer::appliesOn($row, new \DateTimeImmutable($day)));
    }

    public function testRowShowsSlotTargetAndValidity(): void
    {
        $row = $this->viewer()->renderRow([
            'id' => 4, 'name' => 'Dovolená', 'slot' => 'afterRows', 'docState' => 40,
            'prints' => '["docs.invoicesOut.invoice","docs.cashDocs.cash"]', 'doc_types' => '["invno"]',
            'number_series' => null, 'language' => 'de',
            'valid_from' => '2020-01-01', 'valid_to' => '2099-12-31', 'order_pos' => 0,
        ]);

        $this->assertSame(4, $row['id']);
        $this->assertSame('Dovolená', $row['t1']);
        $this->assertSame(
            [['text' => 'Za řádky', 'class' => 'primary'], ['text' => 'Platí dnes', 'class' => 'success']],
            $row['i1'],
        );
        $this->assertSame('Faktura, Pokladní doklad · němčina · jen vybrané typy a řady', $row['t2']['text']);
        $this->assertSame('2020-01-01 – 2099-12-31', $row['t3']);
        $this->assertSame('done', $row['stateStyle']);
    }

    public function testUntargetedDraftRow(): void
    {
        $row = $this->viewer()->renderRow([
            'id' => 5, 'name' => 'Rozpracovaný', 'slot' => 'emailBody', 'docState' => 10,
            'prints' => null, 'doc_types' => null, 'number_series' => null, 'language' => null,
            'valid_from' => null, 'valid_to' => null, 'order_pos' => 0,
        ]);

        $this->assertSame([['text' => 'Text e-mailu', 'class' => 'primary']], $row['i1']);
        $this->assertSame('Všechny tisky', $row['t2']['text']);
        $this->assertNull($row['t3']);
        $this->assertSame('concept', $row['stateStyle']);
    }

    /** @return array<string, mixed> */
    private static function record(string $slot, string $text): array
    {
        return [
            'id' => 6, 'name' => 'Dovolená', 'slot' => $slot, 'text' => $text, 'note' => 'do konce srpna',
            'prints' => null, 'doc_types' => null, 'number_series' => null, 'language' => null,
            'valid_from' => null, 'valid_to' => null, 'order_pos' => 0, 'docState' => 40,
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function markdownSlots(): iterable
    {
        yield 'stránka tisku' => ['footer'];
        yield 'text e-mailu'  => ['emailBody'];
    }

    #[DataProvider('markdownSlots')]
    public function testDetailShowsMarkdownTextFormatted(string $slot): void
    {
        $text    = "## Dovolená\n\nDoklad {{ data.document.number }} vyřídíme **po 1. 9.**";
        $content = $this->viewer(self::record($slot, $text))->renderDetail(6)['tabs'][0]['content'];

        $this->assertSame('composite', $content['type']);
        $this->assertSame(['properties', 'heading', 'markdown'], array_column($content['blocks'], 'type'));
        // Text je šablona — značky Twig se zvýrazní jako v editoru (#192 D16).
        $this->assertSame(['type' => 'markdown', 'text' => $text, 'template' => true], $content['blocks'][2]);
        // Zdrojový Markdown se mezi vlastnostmi neopakuje; poznámka zůstává.
        $values = array_column($content['blocks'][0]['groups'][0]['items'], 'value');
        $this->assertNotContains($text, $values);
        $this->assertContains('do konce srpna', $values);
    }

    public function testDetailOfEmailSubjectKeepsPlainText(): void
    {
        $text    = 'Faktura {{ data.document.number }} *';
        $content = $this->viewer(self::record('emailSubject', $text))->renderDetail(6)['tabs'][0]['content'];

        // Předmět je prostý text — hvězdička není formátování.
        $this->assertSame('properties', $content['type']);
        $this->assertContains($text, array_column($content['groups'][0]['items'], 'value'));
    }
}
