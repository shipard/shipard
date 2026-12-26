<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core\Defaults;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shipard\Module\Docs\Core\Defaults\DocRowDefaults;
use Shipard\Module\Docs\Core\Defaults\RowVatCodeSource;
use Shipard\Module\Docs\Core\DocHeadVatContext;

/**
 * Výchozí hodnoty řádku dokladu na jednom místě (#166 D40, D42, D43, D49,
 * D50): pohyb podle typu položky, obsah z karty položky, množství 1 a první
 * kód DPH nabídky — jen tam, kde klíč v datech chybí.
 *
 * Kód DPH z daňové skupiny položky a cena podle režimu dokladu (#223 D7, D8,
 * D10, D12, U23–U26) mají testy ve druhé půlce souboru.
 */
class DocRowDefaultsTest extends TestCase
{
    use DefaultsFixtures;

    /** Položky: 1 služba s cenou a jednotkou, 2 zásoba bez ceny, 3 ostatní. */
    private const ITEMS = [
        1 => ['name' => 'Správa IT', 'sales_price_no_vat' => '5000.00', 'unit' => 8, 'item_type' => 0],
        2 => ['name' => 'Kabel', 'sales_price_no_vat' => null, 'unit' => null, 'item_type' => 1],
        3 => ['name' => 'Poštovné', 'sales_price_no_vat' => '0.00', 'unit' => 2, 'item_type' => 3],
    ];

    /**
     * Položky s daňovou skupinou a cenami: 10 základní s oběma cenami,
     * 11 snížená jen s cenou s DPH, 12 snížená jen s cenou bez DPH,
     * 13 vlastní skupina s platností, 14 skupina, kterou číselník nezná,
     * 15 bez skupiny jen s cenou s DPH, 16 skupina s kódem bez sazby k datu,
     * 17 základní bez cen, 18 a 19 „Mimo DPH“ jen s jednou z cen.
     */
    private const GROUP_ITEMS = [
        10 => ['name' => 'Služba', 'sales_price_no_vat' => '1000.0000', 'sales_price_with_vat' => '1210.00', 'vat_group' => 1, 'item_type' => 0],
        11 => ['name' => 'Kniha', 'sales_price_no_vat' => null, 'sales_price_with_vat' => '35.00', 'vat_group' => 2, 'item_type' => 1],
        12 => ['name' => 'Sešit', 'sales_price_no_vat' => '31.2500', 'sales_price_with_vat' => null, 'vat_group' => 2, 'item_type' => 1],
        13 => ['name' => 'Sezónní', 'sales_price_no_vat' => '500.0000', 'sales_price_with_vat' => null, 'vat_group' => 3, 'item_type' => 0],
        14 => ['name' => 'Osiřelá', 'sales_price_no_vat' => '100.0000', 'sales_price_with_vat' => null, 'vat_group' => 9, 'item_type' => 0],
        15 => ['name' => 'Bez skupiny', 'sales_price_no_vat' => '0.0000', 'sales_price_with_vat' => '1210.00', 'vat_group' => null, 'item_type' => 0],
        16 => ['name' => 'Stará sazba', 'sales_price_no_vat' => null, 'sales_price_with_vat' => '110.00', 'vat_group' => 4, 'item_type' => 0],
        17 => ['name' => 'Bez cen', 'sales_price_no_vat' => null, 'sales_price_with_vat' => null, 'vat_group' => 1, 'item_type' => 0],
        18 => ['name' => 'Záloha na obal', 'sales_price_no_vat' => null, 'sales_price_with_vat' => '3.00', 'vat_group' => 5, 'item_type' => 3],
        19 => ['name' => 'Kauce', 'sales_price_no_vat' => '500.0000', 'sales_price_with_vat' => null, 'vat_group' => 5, 'item_type' => 3],
    ];

    /** Skupiny: 1, 2 a 5 základní (kódy z konfigurace země), 3 a 4 vlastní. */
    private const VAT_GROUPS = [
        1 => ['system_code' => 'standard'],
        2 => ['system_code' => 'reduced', 'name' => 'Snížená sazba'],
        3 => ['system_code' => null, 'name' => 'Sezónní zboží', 'rows' => [
            ['country' => 'cz', 'valid_from' => '2026-01-01', 'valid_to' => '2026-03-31', 'vat_code' => 'cz-121'],
            ['country' => 'cz', 'valid_from' => '2026-09-01', 'vat_code' => 'cz-120'],
        ]],
        4 => ['system_code' => null, 'rows' => [['country' => 'cz', 'vat_code' => 'cz-311']]],
        5 => ['system_code' => 'outOfScope'],
    ];

    /** @param array<string, mixed> $settings nastavení zdroje dat (`economy.vatAgenda`) */
    private function defaults(array $settings = []): DocRowDefaults
    {
        return new DocRowDefaults(
            $this->db(settings: $settings, items: self::ITEMS + self::GROUP_ITEMS, vatGroups: self::VAT_GROUPS),
            $this->realConfig(),
        );
    }

    /**
     * Kontext hlavičky z dat — stejnou cestou jako pokyn (hlavička ještě není uložená).
     *
     * @param array<string, mixed> $extra další sloupce hlavičky (místo plnění, datum sazby, oprava)
     */
    private function head(string $docType, int $vatMode = 1, int $cashDir = 0, ?int $registration = 7, array $extra = []): array
    {
        return DocHeadVatContext::fromHead($extra + [
            'doc_type'         => $docType,
            'cash_dir'         => $cashDir,
            'vat_mode'         => $vatMode,
            'vat_place'        => 0,
            'issue_date'       => '2026-06-10',
            'vat_registration' => $registration,
        ], $this->db(), $this->realConfig());
    }

    // ── Pohyb ────────────────────────────────────────────────────────────────

    public function testOperationFollowsItemTypeMap(): void
    {
        $defaults = $this->defaults();

        $this->assertSame('sale.services', $defaults->operationFor($this->head('invno'), 0));
        $this->assertSame('sale.goods', $defaults->operationFor($this->head('invno'), 1));
        $this->assertSame('purchase.services', $defaults->operationFor($this->head('invni'), 0));
        $this->assertSame('purchase.other', $defaults->operationFor($this->head('invni'), 3));
    }

    /** Typ položky mimo mapu: výchozí pohyb mapy typu dokladu. */
    public function testItemTypeOutsideTheMapTakesMapDefault(): void
    {
        $defaults = $this->defaults();

        $this->assertSame('sale.services', $defaults->operationFor($this->head('invno'), 3), 'invno nemá sale.other');
        $this->assertSame('sale.goods', $defaults->operationFor($this->head('cashreg'), 3));
    }

    /**
     * Řádek bez položky: první pohyb nabídky, ne výchozí pohyb mapy —
     * *Účetní položka* přijaté faktury bez položky nejde potvrdit.
     */
    public function testRowWithoutItemTakesFirstOfferedOperation(): void
    {
        $defaults = $this->defaults();

        $this->assertSame('purchase.goods', $defaults->operationFor($this->head('invni'), null));
        $this->assertSame('sale.services', $defaults->operationFor($this->head('invno'), null));
        $this->assertSame('sale.services', $defaults->operationFor($this->head('cashreg'), null));
    }

    /** Typ dokladu bez záznamu v mapě: první pohyb nabídky (podle směru pokladního dokladu). */
    public function testDocTypeWithoutMapTakesFirstOfferedOperation(): void
    {
        $defaults = $this->defaults();

        $this->assertSame('sale.services', $defaults->operationFor($this->head('invpo'), 1));
        $this->assertSame('purchase.goods', $defaults->operationFor($this->head('invpi'), 0));
        $this->assertSame('sale.services', $defaults->operationFor($this->head('cash', cashDir: 1), null));
        $this->assertSame('purchase.goods', $defaults->operationFor($this->head('cash', cashDir: 2), null));
        $this->assertSame('acc.record', $defaults->operationFor($this->head('cmnbkp', vatMode: 0), null));
    }

    public function testOperationWithoutHeadIsNull(): void
    {
        $this->assertNull($this->defaults()->operationFor(null, 0));
    }

    public function testAutomaticOperationIsEmptyMappedOrFirstOffered(): void
    {
        $defaults = $this->defaults();
        $head = $this->head('invni');

        $this->assertTrue($defaults->isAutomaticOperation($head, ''));
        $this->assertTrue($defaults->isAutomaticOperation($head, 'acc.entry'), 'výchozí pohyb mapy');
        $this->assertTrue($defaults->isAutomaticOperation($head, 'purchase.services'), 'hodnota mapy');
        $this->assertTrue($defaults->isAutomaticOperation($head, 'purchase.goods'), 'první v nabídce');
        $this->assertFalse($defaults->isAutomaticOperation($head, 'purchase.advanceDeduction'), 'ručně zvolený zvláštní pohyb');
        $this->assertFalse($defaults->isAutomaticOperation($head, 'purchase.asset'));
    }

    // ── Řádek ────────────────────────────────────────────────────────────────

    public function testItemRowGetsOperationContentQuantityAndVatCode(): void
    {
        $row = ['row_kind' => 1, 'item' => 1];
        $filled = $this->defaults()->apply($row, $this->head('invno'));

        $this->assertSame(['operation', 'description', 'unit_price', 'unit', 'quantity', 'vat_code'], $filled);
        $this->assertSame('sale.services', $row['operation']);
        $this->assertSame('Správa IT', $row['description']);
        $this->assertSame(5000.0, $row['unit_price']);
        $this->assertSame(8, $row['unit']);
        $this->assertSame(1, $row['quantity']);
        $this->assertSame('cz-120', $row['vat_code'], 'první kód nabídky tuzemsko / výstup');
    }

    /** Položka bez ceny a jednotky: doplní se jen text; nulová cena se nepočítá. */
    public function testItemWithoutPriceAndUnitFillsOnlyDescription(): void
    {
        $row = ['item' => 2];
        $filled = $this->defaults()->apply($row, $this->head('invno'));

        $this->assertSame(['operation', 'description', 'quantity', 'vat_code'], $filled);
        $this->assertArrayNotHasKey('unit_price', $row);
        $this->assertArrayNotHasKey('unit', $row);

        $row = ['item' => 3];
        $this->defaults()->apply($row, $this->head('invno'));
        $this->assertArrayNotHasKey('unit_price', $row, 'cena 0 na kartě = nevyplněná');
    }

    /** Řádek bez položky: pohyb, množství a kód DPH. */
    public function testRowWithoutItemGetsOperationQuantityAndVatCode(): void
    {
        $row = ['description' => 'Práce'];
        $filled = $this->defaults()->apply($row, $this->head('invni'));

        $this->assertSame(['operation', 'quantity', 'vat_code'], $filled);
        $this->assertSame('purchase.goods', $row['operation'], 'bez položky první pohyb nabídky');
        $this->assertSame('Práce', $row['description']);
    }

    /** D50: přítomný klíč vyhrává — hodnota i výslovné `null`. */
    public function testPresentKeysWinIncludingNull(): void
    {
        $row = [
            'item' => 1, 'operation' => 'sale.goods', 'description' => 'Vlastní text',
            'unit_price' => 4200, 'unit' => null, 'quantity' => 3, 'vat_code' => null,
        ];
        $before = $row;
        $filled = $this->defaults()->apply($row, $this->head('invno'));

        $this->assertSame([], $filled);
        $this->assertSame($before, $row);
    }

    public function testHeadWithoutVatGetsNoVatCode(): void
    {
        $row = ['item' => 1];
        $filled = $this->defaults()->apply($row, $this->head('invno', vatMode: 0));

        $this->assertNotContains('vat_code', $filled);
        $this->assertArrayNotHasKey('vat_code', $row);
    }

    /** Bez registrace není země číselníku — nabídka je prázdná a řádek zůstane bez kódu. */
    public function testHeadWithoutRegistrationGetsNoVatCode(): void
    {
        $row = ['item' => 1];
        $this->defaults()->apply($row, $this->head('invno', registration: null));

        $this->assertArrayNotHasKey('vat_code', $row);
    }

    /** Importní mód (D49): obsah řádku se nedoplňuje, pohyb ano. */
    public function testWithoutContentOnlyOperationIsFilled(): void
    {
        $row = ['item' => 1];
        $filled = $this->defaults()->apply($row, $this->head('invno'), content: false);

        $this->assertSame(['operation'], $filled);
        $this->assertSame(['item' => 1, 'operation' => 'sale.services'], $row);
    }

    public function testTextRowGetsNothing(): void
    {
        $text = ['row_kind' => 0];
        $this->assertSame([], $this->defaults()->apply($text, $this->head('invno')));
        $this->assertSame(['row_kind' => 0], $text);
    }

    /** Řádek kontace (strana na řádku): jen pohyb — jako nový řádek účetního dokladu ve formuláři. */
    public function testContationRowGetsOnlyOperation(): void
    {
        $contation = ['acc_side' => 0, 'account' => 12];
        $this->assertSame(['operation'], $this->defaults()->apply($contation, $this->head('cmnbkp', vatMode: 0)));
        $this->assertSame(['acc_side' => 0, 'account' => 12, 'operation' => 'acc.record'], $contation);

        $explicit = ['acc_side' => 1, 'operation' => 'acc.item'];
        $this->assertSame([], $this->defaults()->apply($explicit, $this->head('cmnbkp', vatMode: 0)));
        $this->assertSame(['operation'], $this->defaults()->defaultableColumns(['acc_side' => 0], true));
    }

    /** Pohyb se stranou na řádku (účetní doklad): doplní se pohyb a dál nic. */
    public function testRowSideOperationStopsAfterOperation(): void
    {
        $row = [];
        $filled = $this->defaults()->apply($row, $this->head('cmnbkp', vatMode: 0));

        $this->assertSame(['operation'], $filled);
        $this->assertSame(['operation' => 'acc.record'], $row);
    }

    // ── Kód DPH z daňové skupiny položky (#223 D8, D10, D12) ─────────────────

    public function testBuiltInGroupGivesItsCode(): void
    {
        $defaults = $this->defaults();
        $head = $this->head('invno');

        $standard = $defaults->vatCodeFor(['item' => 10], $head);
        $this->assertSame(RowVatCodeSource::Group, $standard->source);
        $this->assertSame('cz-120', $standard->code);
        $this->assertSame(1, $standard->vatGroup);
        $this->assertSame('2026-06-10', $standard->date);
        $this->assertTrue($standard->decidedByGroup());

        $this->assertSame('cz-121', $defaults->vatCodeFor(['item' => 11], $head)->code, 'snížená není první kód nabídky');
    }

    /**
     * D13: základní skupina „Mimo DPH“ dá kód mimo rekapitulaci a cenu
     * položky beze změny — cena s DPH se rovná ceně bez DPH v obou režimech.
     */
    public function testOutOfScopeGroupGivesItsCodeAndThePriceAsItIs(): void
    {
        $defaults = $this->defaults();

        $code = $defaults->vatCodeFor(['item' => 18], $this->head('invno'));
        $this->assertSame(RowVatCodeSource::Group, $code->source);
        $this->assertSame('cz-000', $code->code);
        $this->assertSame(5, $code->vatGroup);

        foreach ([1, 2] as $vatMode) {
            $deposit = ['item' => 18];
            $defaults->apply($deposit, $this->head('invno', vatMode: $vatMode));
            $this->assertSame('cz-000', $deposit['vat_code']);
            $this->assertSame(3.0, $deposit['unit_price'], "jen cena s DPH, režim {$vatMode}");

            $bail = ['item' => 19];
            $defaults->apply($bail, $this->head('invno', vatMode: $vatMode));
            $this->assertSame('cz-000', $bail['vat_code']);
            $this->assertSame(500.0, $bail['unit_price'], "jen cena bez DPH, režim {$vatMode}");
        }
    }

    /** Vlastní skupina: kód podle platnosti řádku k datu sazby. */
    public function testCustomGroupFollowsValidityOfItsRows(): void
    {
        $defaults = $this->defaults();
        $at = fn (string $date): array => $this->head('invno', extra: ['issue_date' => $date]);

        $this->assertSame('cz-121', $defaults->vatCodeFor(['item' => 13], $at('2026-02-10'))->code);
        $this->assertSame('cz-120', $defaults->vatCodeFor(['item' => 13], $at('2026-10-01'))->code);

        $gap = $defaults->vatCodeFor(['item' => 13], $at('2026-06-10'));
        $this->assertSame(RowVatCodeSource::GroupWithoutCode, $gap->source);
        $this->assertNull($gap->code);
        $this->assertSame(3, $gap->vatGroup);
        $this->assertSame('2026-06-10', $gap->date);
    }

    /** D12: skupina bez kódu k datu nedosazuje nic — ani první kód nabídky. */
    public function testGroupWithoutCodeLeavesTheRowExplicitlyWithoutCode(): void
    {
        $defaults = $this->defaults();
        $head = $this->head('invno', extra: ['issue_date' => '2020-06-10']);

        $this->assertSame(RowVatCodeSource::GroupWithoutCode, $defaults->vatCodeFor(['item' => 11], $head)->source, 'snížená 2015–2023');
        $this->assertSame(RowVatCodeSource::GroupWithoutCode, $defaults->vatCodeFor(['item' => 14], $this->head('invno'))->source, 'skupina mimo číselník');

        $row = ['item' => 12];
        $filled = $defaults->apply($row, $head);

        $this->assertSame(['operation', 'description', 'unit_price', 'quantity', 'vat_code'], $filled, '`null` je mezi doplněnými');
        $this->assertArrayHasKey('vat_code', $row);
        $this->assertNull($row['vat_code']);
        $this->assertSame(31.25, $row['unit_price'], 'cena režimu vyplněná přímo se bere i bez kódu');
    }

    /** Kód skupiny bez sazby k datu řádek dostane — hlásí ho až validace dokladu. */
    public function testGroupCodeWithoutRateIsStillTheCode(): void
    {
        $defaults = $this->defaults();
        $code = $defaults->vatCodeFor(['item' => 16], $this->head('invno'));

        $this->assertSame(RowVatCodeSource::Group, $code->source);
        $this->assertSame('cz-311', $code->code);
        $this->assertNull($defaults->unitPriceFor(['item' => 16, 'vat_code' => 'cz-311'], $this->head('invno')), 'bez sazby se nic nepočítá');
        $this->assertSame(110.0, $defaults->unitPriceFor(['item' => 16, 'vat_code' => 'cz-311'], $this->head('invno', vatMode: 2)));
    }

    public function testItemWithoutGroupAndRowWithoutItemTakeTheDefaultCode(): void
    {
        $defaults = $this->defaults();
        $head = $this->head('invno');

        foreach ([['item' => 15], ['item' => 1], ['description' => 'Práce'], ['item' => 999]] as $row) {
            $code = $defaults->vatCodeFor($row, $head);
            $this->assertSame(RowVatCodeSource::Default, $code->source);
            $this->assertSame('cz-120', $code->code);
            $this->assertNull($code->vatGroup);
            $this->assertFalse($code->decidedByGroup());
        }
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function headsOutsideDomesticSale(): iterable
    {
        yield 'přijatá faktura' => ['invni', []];
        yield 'dodání do EU' => ['invno', ['vat_place' => 1]];
        yield 'vývoz' => ['invno', ['vat_place' => 2]];
        yield 'pokladní výdej' => ['cash', ['cash_dir' => 2]];
    }

    /** D10: skupina platí jen pro prodej v tuzemsku — jinde výchozí kód nabídky a cena bez DPH. */
    #[DataProvider('headsOutsideDomesticSale')]
    public function testOutsideDomesticSaleTheGroupIsNotUsed(string $docType, array $extra): void
    {
        $defaults = $this->defaults();
        $head = $this->head($docType, vatMode: 2, extra: $extra);
        $this->assertFalse(DocRowDefaults::isDomesticSale($head));

        $withGroup = $defaults->vatCodeFor(['item' => 11], $head);
        $withoutItem = $defaults->vatCodeFor([], $head);
        $this->assertSame(RowVatCodeSource::Default, $withGroup->source);
        $this->assertSame($withoutItem->code, $withGroup->code);
        $this->assertNotSame('cz-121', $withGroup->code);

        // U25: jen cena bez DPH, nic se nepočítá — ani v režimu z ceny celkem.
        $this->assertSame(1000.0, $defaults->unitPriceFor(['item' => 10, 'vat_code' => $withGroup->code], $head));
        $this->assertNull($defaults->unitPriceFor(['item' => 11, 'vat_code' => $withGroup->code], $head));
    }

    public function testDomesticSaleNeedsOutputDirectionDomesticPlaceAndCountry(): void
    {
        $this->assertTrue(DocRowDefaults::isDomesticSale($this->head('invno')));
        $this->assertTrue(DocRowDefaults::isDomesticSale($this->head('cashreg')));
        $this->assertTrue(DocRowDefaults::isDomesticSale($this->head('cash', cashDir: 1)));
        $this->assertFalse(DocRowDefaults::isDomesticSale($this->head('invno', registration: null)), 'bez země registrace');
        $this->assertFalse(DocRowDefaults::isDomesticSale(null));
    }

    /** Datum sazby dokladu, vlastní datum řádku a opravný doklad — vždy `VatRateDates::lineDate()`. */
    public function testGroupIsResolvedAtTheRateDateOfTheRow(): void
    {
        $defaults = $this->defaults();

        $document = $this->head('invno', extra: ['vat_rate_source' => 1, 'vat_rate_date' => '2020-05-05']);
        $this->assertSame(RowVatCodeSource::GroupWithoutCode, $defaults->vatCodeFor(['item' => 11], $document)->source);

        $rows = $this->head('invno', extra: ['vat_rate_source' => 2]);
        $own = $defaults->vatCodeFor(['item' => 11, 'vat_rate_date' => '2014-03-01'], $rows);
        $this->assertSame('cz-121', $own->code);
        $this->assertSame('2014-03-01', $own->date);
        $this->assertSame(RowVatCodeSource::GroupWithoutCode, $defaults->vatCodeFor(['item' => 11, 'vat_rate_date' => '2020-03-01'], $rows)->source);
        $this->assertSame('2026-06-10', $defaults->vatCodeFor(['item' => 11], $rows)->date, 'řádek bez data = automatika');

        $corrective = $this->head('invno', extra: ['corrective' => 1, 'corrected_doc_date' => '2014-06-01']);
        $this->assertSame('2014-06-01', $defaults->vatCodeFor(['item' => 11], $corrective)->date);
        // Sazba k datu původního plnění: 35,00 při tehdejších 15 %.
        $this->assertSame(30.4348, $defaults->unitPriceFor(['item' => 11, 'vat_code' => 'cz-121'], $corrective));
    }

    public function testHeadWithoutVatGivesNoCodeEvenWithGroup(): void
    {
        $code = $this->defaults()->vatCodeFor(['item' => 10], $this->head('invno', vatMode: 0));

        $this->assertSame(RowVatCodeSource::Default, $code->source);
        $this->assertNull($code->code);
    }

    /** Poslaný kód i poslané `null` mají přednost — a cena se počítá kódem, který řádek nese. */
    public function testPostedCodeAndPostedNullWinOverTheGroup(): void
    {
        $defaults = $this->defaults();

        $row = ['item' => 11, 'vat_code' => 'cz-120'];
        $filled = $defaults->apply($row, $this->head('invno'));
        $this->assertNotContains('vat_code', $filled);
        $this->assertSame('cz-120', $row['vat_code']);
        $this->assertSame(28.9256, $row['unit_price'], '35,00 při 21 % poslaného kódu, ne 12 % skupiny');

        $row = ['item' => 11, 'vat_code' => null];
        $filled = $defaults->apply($row, $this->head('invno'));
        $this->assertNotContains('vat_code', $filled);
        $this->assertNull($row['vat_code']);
        $this->assertArrayNotHasKey('unit_price', $row, 'bez kódu se cena nedopočítá');
    }

    // ── Cena položky podle režimu dokladu (#223 D7, U23–U26) ────────────────

    /**
     * Kód před cenou (U23): řádek dostane kód skupiny a cenu dopočtenou jeho
     * sazbou; výčet doplněných sloupců drží pořadí sloupců řádku.
     */
    public function testApplyFillsCodeFirstAndPriceByItsRate(): void
    {
        $fromBase = ['item' => 11];
        $filled = $this->defaults()->apply($fromBase, $this->head('invno'));
        $this->assertSame(['operation', 'description', 'unit_price', 'quantity', 'vat_code'], $filled);
        $this->assertSame('cz-121', $fromBase['vat_code']);
        $this->assertSame(31.25, $fromBase['unit_price'], '35,00 s DPH při 12 %');

        $fromTotal = ['item' => 12];
        $this->defaults()->apply($fromTotal, $this->head('cashreg', vatMode: 2));
        $this->assertSame('cz-121', $fromTotal['vat_code']);
        $this->assertSame(35.0, $fromTotal['unit_price'], '31,25 bez DPH při 12 % a zpět');

        $both = ['item' => 10];
        $this->defaults()->apply($both, $this->head('cashreg', vatMode: 2));
        $this->assertSame(1210.0, $both['unit_price'], 'obě ceny vyplněné: režim z ceny celkem bere cenu s DPH');
    }

    /**
     * Režim × vyplněné ceny u prodeje v tuzemsku s kódem snížené sazby (12 %).
     *
     * @return iterable<string, array{0: int, 1: ?string, 2: ?string, 3: ?float}>
     */
    public static function pricesByMode(): iterable
    {
        yield 'ze základu, obě' => [1, '31.25', '35.00', 31.25];
        yield 'ze základu, jen bez DPH' => [1, '31.25', null, 31.25];
        yield 'ze základu, jen s DPH' => [1, null, '35.00', 31.25];
        yield 'ze základu, žádná' => [1, null, null, null];
        yield 'z ceny celkem, obě' => [2, '31.25', '35.00', 35.0];
        yield 'z ceny celkem, jen s DPH' => [2, null, '35.00', 35.0];
        yield 'z ceny celkem, jen bez DPH' => [2, '31.25', null, 35.0];
        yield 'z ceny celkem, žádná' => [2, null, null, null];
        yield 'bez DPH, obě' => [0, '31.25', '35.00', 31.25];
        yield 'bez DPH, jen bez DPH' => [0, '31.25', null, 31.25];
        yield 'bez DPH u plátce, jen s DPH' => [0, null, '35.00', null];
        yield 'bez DPH, žádná' => [0, null, null, null];
        yield 'nesouhlasící ceny se neopravují' => [2, '10.00', '99.00', 99.0];
    }

    #[DataProvider('pricesByMode')]
    public function testUnitPriceByVatModeAndFilledPrices(int $vatMode, ?string $noVat, ?string $withVat, ?float $expected): void
    {
        $defaults = new DocRowDefaults($this->db(items: [
            5 => ['name' => 'Kniha', 'sales_price_no_vat' => $noVat, 'sales_price_with_vat' => $withVat, 'vat_group' => 2, 'item_type' => 1],
        ], vatGroups: self::VAT_GROUPS), $this->realConfig());

        $this->assertSame($expected, $defaults->unitPriceFor(['item' => 5, 'vat_code' => 'cz-121'], $this->head('invno', vatMode: $vatMode)));
    }

    /** U26: doklad Bez DPH — neplátce nemá jinou cenu než s DPH, plátce ji tam nedostane. */
    public function testDocumentWithoutVatTakesPriceWithVatOnlyForNonPayer(): void
    {
        $head = $this->head('invno', vatMode: 0);

        $nonPayer = $this->defaults(['economy.vatAgenda' => false]);
        $this->assertSame(35.0, $nonPayer->unitPriceFor(['item' => 11], $head), 'jen cena s DPH');
        $this->assertSame(1000.0, $nonPayer->unitPriceFor(['item' => 10], $head), 'cena bez DPH má přednost');
        $this->assertSame(35.0, $nonPayer->unitPriceFor(['item' => 11], null), 'bez kontextu jako doklad Bez DPH');

        $this->assertNull($this->defaults(['economy.vatAgenda' => true])->unitPriceFor(['item' => 11], $head));
        $this->assertNull($this->defaults()->unitPriceFor(['item' => 11], $head), 'nerozhodnutá agenda = plátce');

        $row = ['item' => 11];
        $filled = $nonPayer->apply($row, $head);
        $this->assertSame(['operation', 'description', 'unit_price', 'quantity'], $filled);
        $this->assertSame(35.0, $row['unit_price']);
    }

    /** U24: kód, u kterého odběratel daň neplatí, bere cenu bez DPH i v režimu z ceny celkem. */
    public function testNoPayTaxCodeTakesThePriceWithoutVat(): void
    {
        $defaults = $this->defaults();
        $fromTotal = $this->head('invno', vatMode: 2);

        $this->assertSame(1000.0, $defaults->unitPriceFor(['item' => 10, 'vat_code' => 'cz-150'], $fromTotal), 'přenesení daňové povinnosti');
        $this->assertSame(1210.0, $defaults->unitPriceFor(['item' => 10, 'vat_code' => 'cz-120'], $fromTotal));
        $this->assertSame(1000.0, $defaults->unitPriceFor(['item' => 15, 'vat_code' => 'cz-150'], $fromTotal), '1 210 s DPH při 21 % kódu');
    }

    /** Bez kódu a s neznámým kódem se nic nepočítá; „Mimo DPH“ je sazba 0. */
    public function testPriceIsComputedOnlyWithTheRateOfTheRowCode(): void
    {
        $defaults = $this->defaults();
        $fromBase = $this->head('invno');
        $fromTotal = $this->head('invno', vatMode: 2);

        foreach ([[], ['vat_code' => null], ['vat_code' => ''], ['vat_code' => 'cz-999']] as $code) {
            $this->assertNull($defaults->unitPriceFor(['item' => 11] + $code, $fromBase));
            $this->assertNull($defaults->unitPriceFor(['item' => 12] + $code, $fromTotal));
            $this->assertSame(35.0, $defaults->unitPriceFor(['item' => 11] + $code, $fromTotal), 'cena režimu přímo z položky');
        }

        $this->assertSame(500.0, $defaults->unitPriceFor(['item' => 13, 'vat_code' => 'cz-000'], $fromTotal));
        $this->assertSame(35.0, $defaults->unitPriceFor(['item' => 11, 'vat_code' => 'cz-000'], $fromBase));
        $this->assertSame(31.25, $defaults->unitPriceFor(['item' => 12, 'vat_code' => 'cz-124'], $fromTotal), 'osvobozeno = 0 %');
    }

    public function testPriceNeedsAnItem(): void
    {
        $defaults = $this->defaults();

        $this->assertNull($defaults->unitPriceFor([], $this->head('invno')));
        $this->assertNull($defaults->unitPriceFor(['item' => 999], $this->head('invno')));
        $this->assertNull($defaults->unitPriceFor(['item' => 17, 'vat_code' => 'cz-120'], $this->head('invno')));
    }

    // ── Kód z jiného období skupiny (#223 U37, U38) ──────────────────────────

    /** Faktura vydaná s datem sazby `$date`. @return array<string, mixed> */
    private function saleAt(string $date, array $extra = []): array
    {
        return $this->head('invno', extra: $extra + ['issue_date' => $date, 'vat_duzp' => $date]);
    }

    /** Hranice platnosti vlastní skupiny přejetá oběma směry: řádek drží kód druhého období. */
    public function testCodeOfAnotherPeriodOfTheGroupIsStaleInBothDirections(): void
    {
        $defaults = $this->defaults();

        $before = $defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120'], $this->saleAt('2026-02-10'));
        $this->assertNotNull($before, 'datum před hranicí, řádek má kód po ní');
        $this->assertSame(RowVatCodeSource::Group, $before->source);
        $this->assertSame(['cz-121', 3, '2026-02-10'], [$before->code, $before->vatGroup, $before->date]);

        $after = $defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-121'], $this->saleAt('2026-10-01'));
        $this->assertNotNull($after, 'datum po hranici, řádek má kód před ní');
        $this->assertSame(['cz-120', '2026-10-01'], [$after->code, $after->date]);

        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-121'], $this->saleAt('2026-02-10')));
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120'], $this->saleAt('2026-10-01')));
        $this->assertSame('Sezónní zboží', $defaults->vatGroupName(3));
        $this->assertNull($defaults->vatGroupName(9));
    }

    /** Mezera v platnosti: skupina k datu kód nemá, řádek drží kód některého jejího období. */
    public function testGapInValidityWithACodeOfTheGroupIsStaleWithoutExpectedCode(): void
    {
        $defaults = $this->defaults();

        foreach (['cz-121', 'cz-120'] as $code) {
            $stale = $defaults->staleGroupCode(['item' => 13, 'vat_code' => $code], $this->saleAt('2026-06-10'));
            $this->assertNotNull($stale, $code);
            $this->assertSame(RowVatCodeSource::GroupWithoutCode, $stale->source);
            $this->assertNull($stale->code);
            $this->assertSame([3, '2026-06-10'], [$stale->vatGroup, $stale->date]);
        }
    }

    /** Kód, který skupina nedává nikdy, zvolil uživatel — nález nemá ani při jiném kódu skupiny. */
    public function testManuallyChosenCodeOutsideTheGroupIsNotStale(): void
    {
        $defaults = $this->defaults();

        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-124'], $this->saleAt('2026-02-10')));
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-124'], $this->saleAt('2026-06-10')), 'mezera');
        $this->assertNull($defaults->staleGroupCode(['item' => 10, 'vat_code' => 'cz-121'], $this->saleAt('2026-02-10')), 'základní skupina');
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-150'], $this->saleAt('2026-02-10')), 'přenesení');
    }

    public function testRowsThatTheGroupDoesNotDecideAreNotStale(): void
    {
        $defaults = $this->defaults();
        $head = $this->saleAt('2026-02-10');

        $this->assertNull($defaults->staleGroupCode(['item' => 15, 'vat_code' => 'cz-121'], $head), 'položka bez skupiny');
        $this->assertNull($defaults->staleGroupCode(['vat_code' => 'cz-120'], $head), 'řádek bez položky');
        $this->assertNull($defaults->staleGroupCode(['item' => 14, 'vat_code' => 'cz-120'], $head), 'skupina, kterou číselník nezná');
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120', 'row_kind' => 0], $head), 'textový řádek');
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120', 'acc_side' => 1], $head), 'řádek kontace');
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120'], null), 'bez hlavičky');
        $this->assertNull(
            $defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120'], $this->saleAt('2026-02-10', ['vat_mode' => 0])),
            'doklad Bez DPH',
        );
    }

    /** Skupina platí jen pro prodej v tuzemsku (D10) — jinde se kód se skupinou neporovnává. */
    public function testOutsideDomesticSaleNothingIsStale(): void
    {
        $defaults = $this->defaults();
        $row = ['item' => 13, 'vat_code' => 'cz-120'];
        $dates = ['issue_date' => '2026-02-10', 'vat_duzp' => '2026-02-10'];

        $this->assertNull($defaults->staleGroupCode($row, $this->head('invni', extra: $dates)), 'přijatý doklad');
        $this->assertNull($defaults->staleGroupCode($row, $this->head('invno', extra: $dates + ['vat_place' => 1])), 'plnění do EU');
        $this->assertNull($defaults->staleGroupCode($row, $this->head('invno', extra: $dates + ['vat_place' => 2])), 'třetí země');
        $this->assertNull($defaults->staleGroupCode($row, $this->head('invno', registration: null, extra: $dates)), 'bez země registrace');
    }

    /** Datum sazby řádku: vlastní datum dokladu, vlastní datum řádku a opravný doklad k původnímu plnění. */
    public function testStaleCodeFollowsTheRateDateOfTheRow(): void
    {
        $defaults = $this->defaults();
        $late = ['issue_date' => '2026-10-01', 'vat_duzp' => '2026-10-01'];

        $document = $this->head('invno', extra: $late + ['vat_rate_source' => 1, 'vat_rate_date' => '2026-02-10']);
        $this->assertSame('cz-121', $defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120'], $document)?->code);
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-121'], $document));

        $rows = $this->head('invno', extra: $late + ['vat_rate_source' => 2]);
        $own = $defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120', 'vat_rate_date' => '2026-03-31'], $rows);
        $this->assertSame(['cz-121', '2026-03-31'], [$own?->code, $own?->date]);
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120'], $rows), 'řádek bez data = automatika');
        $this->assertSame('cz-120', $defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-121'], $rows)?->code);

        $corrective = $this->head('invno', extra: $late + ['corrective' => 1, 'corrected_doc_date' => '2026-02-10']);
        $this->assertSame('2026-02-10', $defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-120'], $corrective)?->date);
        $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => 'cz-121'], $corrective), 'kód původního plnění');
    }

    /** U38: řádek bez kódu hlásí `vat_code_missing`, kód bez sazby k datu `vat_rate_missing` — tady nic. */
    public function testMissingCodeAndCodeWithoutRateAreLeftToTheirOwnChecks(): void
    {
        $defaults = $this->defaults();

        foreach ([null, '', '  '] as $code) {
            $this->assertNull($defaults->staleGroupCode(['item' => 13, 'vat_code' => $code], $this->saleAt('2026-06-10')));
        }
        $this->assertNull($defaults->staleGroupCode(['item' => 13], $this->saleAt('2026-06-10')));
        // Snížená sazba v letech 2015–2023: skupina kód nemá a `cz-121` nemá sazbu.
        $this->assertNull($defaults->staleGroupCode(['item' => 11, 'vat_code' => 'cz-121'], $this->saleAt('2020-05-05')));
    }

    /** Hromadné načtení: jeden dotaz na položky a dva na skupiny, ať je řádků kolik chce. */
    public function testPreloadLoadsItemsAndGroupsOfAllRowsAtOnce(): void
    {
        $defaults = $this->defaults();
        $head = $this->saleAt('2026-02-10');
        $rows = [];
        foreach ([10, 11, 12, 13, 14, 15, 99, 13, 10] as $item) {
            $rows[] = ['item' => $item, 'vat_code' => 'cz-120'];
        }
        $rows[] = ['row_kind' => 0];
        $this->queries = [];

        $defaults->preload($rows);
        $this->assertCount(3, $this->listQueries, 'položky, skupiny, řádky vlastních skupin');

        $stale = array_map(static fn (array $row): bool => $defaults->staleGroupCode($row, $head) !== null, $rows);
        $this->assertSame([false, false, false, true, false, false, false, true, false, false], $stale, 'jen řádky vlastní skupiny 3');
        $defaults->preload($rows);
        $this->assertCount(3, $this->listQueries, 'známé položky a skupiny se znovu nenačítají');
        $this->assertSame([], $this->queriesOn('economy_items'), 'žádný dotaz na položku po řádcích');
    }
}
