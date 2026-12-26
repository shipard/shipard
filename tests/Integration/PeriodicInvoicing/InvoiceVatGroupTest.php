<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\PeriodicInvoicing;

use Shipard\Module\Economy\PeriodicInvoicing\InvoiceBuilder;
use Shipard\Module\Economy\PeriodicInvoicing\Period;
use Shipard\Module\Economy\PeriodicInvoicing\Source\PeriodicInvoicingSource;
use Shipard\Tests\Integration\Exchange\RoundTrip\RoundTripEnvironment;
use Shipard\Tests\Integration\Exchange\RoundTrip\RoundTripFixtures as F;
use Shipard\Tests\Integration\Exchange\RoundTrip\SavedDocument;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Kód DPH na faktuře z periodické fakturace (#223 U27,
 * tasks/items-vat-groups-docs.md commit 4): řádek předpisu s prázdným kódem
 * dostane kód **podle daňové skupiny položky k datu faktury** — generátor
 * kód neposílá ({@see InvoiceBuilder}) a doplní ho pokyn. Faktura za období
 * před změnou skupiny a po ní proto nese jiný kód, aniž by se předpis
 * změnil; výslovný kód řádku platí dál.
 *
 * Skutečný `InvoiceBuilder` → `DocumentApplier` nad zdrojem dat; fixtury
 * a úklid sdílí s testy výměnného formátu ({@see RoundTripEnvironment}).
 */
class InvoiceVatGroupTest extends IntegrationTestCase
{
    use RoundTripEnvironment;

    private const CHANGE_DATE = '2026-07-01';

    /** @var list<array<string, mixed>> řádky posledního pokynu z generátoru */
    private array $lastPayloadRows = [];
    /** @var list<string> kódy nálezů posledního pokynu */
    private array $lastIssueCodes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRoundTripEnvironment();
    }

    protected function onTearDown(): void
    {
        $this->shutdownRoundTripEnvironment();
    }

    public function testInvoiceTakesTheGroupCodeValidAtItsDate(): void
    {
        $f = $this->fixtures;
        $reduced = $f->vatCode('output', 'domestic', 'reduced', date: '2026-06-01');
        $standard = $f->vatCode('output', 'domestic', 'standard', date: self::CHANGE_DATE);
        $this->assertNotSame($reduced, $standard);

        $item = $f->groupItem('ZMENA', $f->vatGroupChangingAt(self::CHANGE_DATE), 100.00, null);
        $rows = [$this->prescriptionRow($item, 'služba se skupinou', null)];

        $before = $this->invoice(new Period('2026-06-01', '2026-06-30'), $rows);
        $this->assertArrayNotHasKey('vat', $this->lastPayloadRows[0], 'generátor prázdný kód neposílá — doplní ho pokyn');
        $after = $this->invoice(new Period('2026-07-01', '2026-07-31'), $rows);

        $this->assertSame([$reduced], array_column($before->rows, 'vat_code'), 'faktura před změnou skupiny');
        $this->assertSame([$standard], array_column($after->rows, 'vat_code'), 'faktura po změně skupiny');
        $this->assertSame(
            [$f->rateAt($reduced, '2026-06-01'), $f->rateAt($standard, self::CHANGE_DATE)],
            [(float) $before->rows[0]['vat_pct'], (float) $after->rows[0]['vat_pct']],
        );
        $this->assertSame([100.0, 100.0], [(float) $before->rows[0]['unit_price'], (float) $after->rows[0]['unit_price']]);
        // Kód je ze skupiny k datu faktury — varování o kódu jiného období nemá (#223 U37).
        $this->assertNotContains('vat_code_group_changed', $this->lastIssueCodes);
    }

    public function testExplicitCodeOfThePrescriptionRowIsKept(): void
    {
        $f = $this->fixtures;
        $standard = $f->vatCode('output', 'domestic', 'standard', date: '2026-06-01');
        $item = $f->groupItem('ZMENA', $f->vatGroupChangingAt(self::CHANGE_DATE), 100.00, null);

        $saved = $this->invoice(
            new Period('2026-06-01', '2026-06-30'),
            [$this->prescriptionRow($item, 'služba s výslovným kódem', $standard)],
        );

        $this->assertSame(['code' => $standard], $this->lastPayloadRows[0]['vat']);
        $this->assertSame([$standard], array_column($saved->rows, 'vat_code'), 'skupina by k datu dala sníženou sazbu');
        // Výslovný kód, který skupina dává až v dalším období: faktura
        // vznikne a nese varování k řádku (#223 U37, U39).
        $this->assertContains('vat_code_group_changed', $this->lastIssueCodes);
    }

    /** @return array<string, mixed> řádek předpisu, jak ho drží tabulka zdroje */
    private function prescriptionRow(int $item, string $description, ?string $vatCode): array
    {
        return [
            'id' => 1, 'order_pos' => 1, 'item' => $item, 'description' => F::PREFIX . ' ' . $description,
            'quantity' => '1.0000', 'unit' => null, 'unit_price' => '100.0000', 'vat_code' => $vatCode,
            'operation' => null, 'valid_from' => null, 'valid_to' => null, 'contributor' => null,
        ];
    }

    /**
     * Koncept faktury za období: pokyn z generátoru uložený applierem.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function invoice(Period $period, array $rows): SavedDocument
    {
        $f = $this->fixtures;
        $source = $this->createStub(PeriodicInvoicingSource::class);
        $source->method('dimensions')->willReturn([]);
        $record = [
            'id' => 1, 'number' => F::PREFIX . '-PF', 'title' => F::PREFIX . ' periodická fakturace',
            'customer' => $f->person('customer'), 'currency' => $f->homeCurrency(), 'payment_reference' => null,
            'inv_periodicity' => 'month', 'inv_from' => '2026-06-01', 'inv_doc_text' => null,
            'inv_doc_type' => 'invno', 'inv_number_series' => $f->seriesId('invno'), 'inv_due_days' => 14,
            'inv_timing' => 'start', 'inv_vat_mode' => 1, 'inv_payment_method' => 1, 'inv_bank_account' => null,
        ];

        $builder = new InvoiceBuilder($this->db->getDibiConnection(), $this->configRuntime, $f->country());
        $built = $builder->build($source, $record, null, $period, $rows);
        $this->lastPayloadRows = $built->canonical['rows'];

        $result = $this->applier->apply($built->canonical);
        $this->assertTrue(
            $result->success,
            "Apply selhal: {$result->errorCode} — {$result->errorMessage}\n"
                . json_encode($result->canonical['_resolve']['issues'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        );
        $this->lastIssueCodes = array_column($result->canonical['_resolve']['issues'] ?? [], 'code');
        return SavedDocument::load($this->db, (int) $result->savedId);
    }
}
