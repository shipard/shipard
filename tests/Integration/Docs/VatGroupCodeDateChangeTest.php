<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Docs;

use Shipard\Tests\Integration\Exchange\RoundTrip\FixtureUnavailable;
use Shipard\Tests\Integration\Exchange\RoundTrip\RoundTripEnvironment;
use Shipard\Tests\Integration\Exchange\RoundTrip\SavedDocument;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Kód DPH řádku neodpovídá daňové skupině po změně data (#223 U37–U42,
 * tasks/items-vat-groups-date-change.md): faktura s položkou z vlastní
 * skupiny, která k hranici mění kód ze snížené sazby na základní. Řádek
 * dostane kód při výběru položky k tehdejšímu datu sazby; když uživatel
 * potom vrátí DUZP před hranici, kód zůstane a doklad to má říct —
 * varováním při uložení i při přechodu do V pořádku, bez změny kódu a částek.
 *
 * Cesta formuláře přes skutečný `FormController` (hlavička, řádek ze
 * sub-formuláře, přechod stavu) nad zdrojem dat; fixtury a úklid sdílí
 * s testy výměnného formátu ({@see RoundTripEnvironment}).
 */
class VatGroupCodeDateChangeTest extends IntegrationTestCase
{
    use RoundTripEnvironment;

    private const CODE = 'vat_code_group_changed';
    private const CHANGE_DATE = '2026-07-01';
    private const AFTER = '2026-07-10';
    private const BEFORE = '2026-06-20';
    private const ENVELOPE = ['format' => 'shpd.docs.document', 'formatVersion' => '1.0'];

    private string $reduced;
    private string $standard;
    private int $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRoundTripEnvironment();
        $f = $this->fixtures;
        try {
            $this->reduced = $f->vatCode('output', 'domestic', 'reduced', date: self::BEFORE);
            $this->standard = $f->vatCode('output', 'domestic', 'standard', date: self::CHANGE_DATE);
            $this->item = $f->groupItem('ZMENA', $f->vatGroupChangingAt(self::CHANGE_DATE), 100.00, null);
        } catch (FixtureUnavailable $e) {
            $this->markTestSkipped($e->getMessage());
        }
    }

    protected function onTearDown(): void
    {
        $this->shutdownRoundTripEnvironment();
    }

    public function testMovingTaxPointBeforeTheBoundaryWarnsOnSaveAndOnConfirmation(): void
    {
        $id = $this->invoiceAt(self::AFTER);
        $this->assertSame([], $this->groupWarnings(), 'kód odpovídá skupině k datu dokladu');
        $saved = SavedDocument::load($this->db, $id);
        $this->assertSame([$this->standard], array_column($saved->rows, 'vat_code'), 'výběr položky dal kód po hranici');

        // Uživatel vrátí DUZP před hranici; řádky v požadavku nejsou a DPPD
        // posílá formulář ještě staré — následuje DUZP až při uložení.
        $head = $this->formPath->edit('docs_core_heads', $id);
        $head['vat_duzp'] = self::BEFORE;
        $this->formPath->save('docs_core_heads', $head, $id);

        $warnings = $this->groupWarnings();
        $this->assertCount(1, $warnings, 'varování v odpovědi uložení');
        $this->assertSame('rows.0.vat_code', $warnings[0]['field']);
        $this->assertStringStartsWith('Řádek 1 (', $warnings[0]['message']);
        $this->assertStringContainsString('dává k 20.06.2026 kód ', $warnings[0]['message']);

        // U40: nic se nepřepisuje samo — kód, cena ani částky dokladu.
        $moved = SavedDocument::load($this->db, $id);
        $this->assertSame(self::BEFORE, substr((string) $moved->head['vat_dppd'], 0, 10));
        $this->assertSame([$this->standard], array_column($moved->rows, 'vat_code'));
        $this->assertSame(self::amounts($saved), self::amounts($moved));

        // U39: i při potvrzení jen varování — doklad jde potvrdit.
        $this->formPath->transition('docs_core_heads', $id, 40);
        $this->assertCount(1, $this->groupWarnings(), 'varování v odpovědi přechodu stavu');
        $confirmed = SavedDocument::load($this->db, $id);
        $this->assertSame(40, (int) $confirmed->head['docState']);
        $this->assertSame(self::amounts($saved), self::amounts($confirmed));
    }

    public function testFixingTheCodeOrTheDateRemovesTheWarning(): void
    {
        $id = $this->invoiceAt(self::AFTER);
        $head = $this->formPath->edit('docs_core_heads', $id);
        $head['vat_duzp'] = self::BEFORE;
        $this->formPath->save('docs_core_heads', $head, $id);
        $this->assertCount(1, $this->groupWarnings());

        // Oprava kódu ve formuláři řádku: uložení řádku varování nepřidává (U41).
        $rowId = (int) SavedDocument::load($this->db, $id)->rows[0]['id'];
        $row = $this->formPath->edit('docs_core_rows', $rowId);
        $row = $this->formPath->change('docs_core_rows', $row, 'vat_code', $this->reduced);
        $this->formPath->save('docs_core_rows', $row, $rowId);
        $this->assertSame([], $this->groupWarnings());

        $this->formPath->save('docs_core_heads', $this->formPath->edit('docs_core_heads', $id), $id);
        $this->assertSame([], $this->groupWarnings(), 'po opravě kódu');

        // Kód před hranicí a DUZP zpět za ní: varování platí i opačným směrem.
        $head = $this->formPath->edit('docs_core_heads', $id);
        $head['vat_duzp'] = self::AFTER;
        $this->formPath->save('docs_core_heads', $head, $id);
        $this->assertCount(1, $this->groupWarnings());
        $this->assertStringContainsString('dává k 10.07.2026 kód ', $this->groupWarnings()[0]['message']);
    }

    /**
     * Pokyn výměnného formátu jde přes tutéž validaci dokladu: výslovně
     * poslaný kód jiného období skupiny je varování v nálezech, doklad
     * vznikne; pokyn bez kódu dostane kód skupiny k datu a varování nemá.
     */
    public function testInstructionWithTheCodeOfAnotherPeriodGetsTheWarning(): void
    {
        $f = $this->fixtures;
        $payload = self::ENVELOPE + [
            'docType'      => 'invoiceIssued',
            'customer'     => '@' . $f->personNumber($f->person('customer')),
            'dates'        => ['issueDate' => self::BEFORE, 'taxPointDate' => self::BEFORE],
            'rows'         => [['item' => '@' . $f->itemCode($this->item), 'vat' => ['code' => $this->standard]]],
            'applyOptions' => ['targetDocState' => 40],
        ];

        $explicit = $this->applier->apply($payload);
        $this->assertTrue($explicit->success, "{$explicit->errorCode} — {$explicit->errorMessage}");
        $this->assertSame(40, (int) SavedDocument::load($this->db, (int) $explicit->savedId)->head['docState']);
        $issues = array_values(array_filter(
            $explicit->canonical['_resolve']['issues'] ?? [],
            static fn (array $issue): bool => ($issue['code'] ?? null) === self::CODE,
        ));
        $this->assertCount(1, $issues);
        $this->assertSame(['warning', 'rows.0.vat.code'], [$issues[0]['severity'], $issues[0]['path']]);

        unset($payload['rows'][0]['vat']);
        $default = $this->applier->apply($payload);
        $this->assertTrue($default->success, "{$default->errorCode} — {$default->errorMessage}");
        $this->assertNotContains(self::CODE, array_column($default->canonical['_resolve']['issues'] ?? [], 'code'));
        $this->assertSame(
            [$this->reduced],
            array_column(SavedDocument::load($this->db, (int) $default->savedId)->rows, 'vat_code'),
        );
    }

    /** Koncept faktury vydané s DUZP `$date` a jedním řádkem s položkou skupiny, cestou formuláře. */
    private function invoiceAt(string $date): int
    {
        $f = $this->fixtures;
        $head = $this->formPath->open('docs_core_heads', ['doc_type' => 'invno', 'number_series' => $f->seriesId('invno')]);
        $head = $this->formPath->change('docs_core_heads', $head, 'partner', $f->person('customer'));
        $head = ['issue_date' => $date, 'accounting_date' => $date, 'vat_duzp' => $date, 'vat_dppd' => $date] + $head;
        $id = $this->formPath->save('docs_core_heads', $head);

        $row = $this->formPath->open('docs_core_rows', ['doc_head' => $id]);
        $row = $this->formPath->change('docs_core_rows', $row, 'item', $this->item);
        $this->formPath->save('docs_core_rows', $row);

        // Uložení hlavičky s řádkem — co formulář dokladu pošle tlačítkem Uložit.
        $this->formPath->save('docs_core_heads', $this->formPath->edit('docs_core_heads', $id), $id);
        return $id;
    }

    /** @return list<array{field: string, code: string, message: string}> */
    private function groupWarnings(): array
    {
        return array_values(array_filter(
            $this->formPath->lastWarnings,
            static fn (array $warning): bool => ($warning['code'] ?? null) === self::CODE,
        ));
    }

    /** @return array<string, mixed> částky hlavičky a řádků, které změna data nesmí posunout */
    private static function amounts(SavedDocument $doc): array
    {
        $pick = static fn (array $row, array $columns): array => array_map(
            static fn (string $column): string => number_format((float) ($row[$column] ?? 0), 2, '.', ''),
            array_combine($columns, $columns),
        );
        return [
            'head' => $pick($doc->head, ['total_base', 'total_vat', 'total_all']),
            'rows' => array_map(
                static fn (array $row): array => $pick($row, ['unit_price', 'vat_pct', 'vat_base', 'vat_amount', 'vat_total']),
                $doc->rows,
            ),
        ];
    }
}
