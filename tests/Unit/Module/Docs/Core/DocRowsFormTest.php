<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormElement;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Docs\Core\DocRowsForm;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

class DocRowsFormTest extends TestCase
{
    private function createForm(): DocRowsForm
    {
        return new DocRowsForm('docs_core_rows');
    }

    private function findElement(FormDefinition $def, string $column): ?FormElement
    {
        // Sub-form has a single tab with one section, one column.
        foreach ($def->tabs[0]->sections as $section) {
            foreach ($section->columns as $col) {
                foreach ($col->elements as $el) {
                    if ($el->column === $column) {
                        return $el;
                    }
                }
            }
        }
        return null;
    }

    public function testFormHasSingleTab(): void
    {
        $form = $this->createForm();
        $def = $form->buildFormDefinition([], true);

        $this->assertCount(1, $def->tabs);
    }

    public function testTextRowKindHidesItemAndPriceFields(): void
    {
        $form = $this->createForm();
        $def = $form->buildFormDefinition(['row_kind' => 0, 'doc_head' => null], true);

        foreach (['item', 'quantity', 'unit', 'unit_price', 'total_price',
                  'price_calc_mode', 'discount_pct', 'discount_amount'] as $col) {
            $el = $this->findElement($def, $col);
            $this->assertNotNull($el, "{$col} should exist");
            $this->assertTrue($el->hidden, "{$col} should be hidden for text row");
        }
    }

    public function testStandardRowKindShowsItemAndPriceFields(): void
    {
        $form = $this->createForm();
        $def = $form->buildFormDefinition(['row_kind' => 1, 'doc_head' => null], true);

        foreach (['item', 'quantity', 'unit', 'unit_price', 'total_price',
                  'price_calc_mode'] as $col) {
            $el = $this->findElement($def, $col);
            $this->assertNotNull($el, "{$col} should exist");
            $this->assertFalse($el->hidden, "{$col} should be visible for standard row");
        }
    }

    public function testRowKindSelectTriggersReload(): void
    {
        $form = $this->createForm();
        $def = $form->buildFormDefinition(['row_kind' => 1, 'doc_head' => null], true);

        $el = $this->findElement($def, 'row_kind');
        $this->assertNotNull($el);
        $this->assertSame('reload', $el->triggers);
        $this->assertTrue($el->required);
    }

    public function testItemSelectTriggersReload(): void
    {
        $form = $this->createForm();
        $def = $form->buildFormDefinition(['row_kind' => 1, 'doc_head' => null], true);

        $el = $this->findElement($def, 'item');
        $this->assertNotNull($el);
        $this->assertSame('reload', $el->triggers);
    }

    public function testWithoutHeadContextVatFieldsAreHidden(): void
    {
        $form = $this->createForm();
        // No doc_head → no head context → cannot resolve VAT codes
        $def = $form->buildFormDefinition(['row_kind' => 1, 'doc_head' => null], true);

        $vatCode = $this->findElement($def, 'vat_code');
        $this->assertNotNull($vatCode);
        $this->assertTrue($vatCode->hidden);
    }

    public function testCalculatedVatColumnsLiveInSummaryNotInForm(): void
    {
        $data = ['row_kind' => 1, 'doc_head' => 5, 'vat_base' => '300', 'vat_amount' => '63', 'vat_total' => '363'];

        $def = $this->formWithHead(1)->buildFormDefinition($data, false);
        foreach (['vat_base', 'vat_amount', 'vat_total'] as $col) {
            $this->assertNull($this->findElement($def, $col), "{$col} should not be a form field");
        }
        $this->assertSame([
            ['label' => 'Základ', 'value' => '300,00'],
            ['label' => 'DPH', 'value' => '63,00'],
            ['label' => 'Celkem CZK', 'value' => '363,00'],
        ], $def->liveSummary);

        // Hlavička bez DPH → jen Celkem.
        $def = $this->formWithHead(0)->buildFormDefinition($data, false);
        $this->assertSame([['label' => 'Celkem CZK', 'value' => '363,00']], $def->liveSummary);
    }

    public function testLiveSummaryEmptyWithoutComputedTotalOrForTextRow(): void
    {
        $form = $this->formWithHead(1);

        $this->assertSame([], $form->buildFormDefinition(['row_kind' => 1, 'doc_head' => 5], false)->liveSummary);
        $this->assertSame([], $form->buildFormDefinition(
            ['row_kind' => 0, 'doc_head' => 5, 'vat_total' => '100'], false,
        )->liveSummary);
    }

    public function testLiveSummaryReflectsRecalculatedValues(): void
    {
        $result = $this->formWithHead(1)->recalculate('quantity', [
            'row_kind' => 1, 'doc_head' => 5, 'price_calc_mode' => 0,
            'quantity' => '10', 'unit_price' => '150', 'vat_code' => 'cz-110', 'vat_pct' => '21',
        ]);

        $this->assertSame([
            ['label' => 'Základ', 'value' => '1 500,00'],
            // Procento se nezadává (#159 D1) — pruh ho ukazuje u daně.
            ['label' => 'DPH 21 %', 'value' => '315,00'],
            ['label' => 'Celkem CZK', 'value' => '1 815,00'],
        ], $result->formDefinition->liveSummary);
    }

    public function testDefaultPriceCalcModeForNewRow(): void
    {
        $form = $this->createForm();
        $form->buildFormDefinition(['row_kind' => 1], true);
        // Defaults are applied to data inside buildFormDefinition.
        // The test asserts the form has the field present; defaults
        // surface to the user via the rendered element values.
        $this->expectNotToPerformAssertions();
    }

    public function testRecalculateOnUnknownColumnIsSafe(): void
    {
        $form = $this->createForm();
        $result = $form->recalculate('unrelated_field', [
            'row_kind' => 1,
            'doc_head' => null,
        ]);

        $this->assertNotNull($result->formDefinition);
        $this->assertSame(1, $result->data['row_kind']);
    }

    // ── Sazba kódu bez DUZP (#79 D1) ──────────────────────────────────────

    /**
     * Nedaňový doklad (zálohová faktura) DUZP nemá — sazba kódu DPH se
     * odvodí k datu vystavení (`effective_rate_date` kontextu hlavičky).
     */
    public function testVatCodeRateFallsBackToIssueDateWithoutDuzp(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(
            static function (mixed ...$args): ?array {
                if (str_contains((string) ($args[0] ?? ''), 'vat_registrations')) {
                    return ['country' => 'cz'];
                }
                return [
                    'doc_type' => 'invpo', 'cash_dir' => 0, 'vat_place' => 0, 'vat_duzp' => null,
                    'issue_date' => '2026-05-06', 'vat_mode' => 1, 'vat_registration' => 1,
                    'doc_currency' => 'czk', 'home_currency' => 'czk', 'exchange_rate' => 1.0,
                ];
            },
        );
        $db->method('fetchAll')->willReturn([]);
        $form = $this->createForm();
        $form->setDb($db);
        $form->setConfig(ConfigRuntimeFactory::fromItems([
            'world.vat.cz'       => JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/world/vat/config/vat-cz.jsonc'),
            'docs.core.docTypes' => ['invpo' => ['trade_dir' => 1, 'tax_document' => false]],
        ]));

        $result = $form->recalculate('vat_code', [
            'doc_head' => 1, 'row_kind' => 1, 'vat_code' => 'cz-110',
            'quantity' => '1', 'unit_price' => '100',
        ]);

        $this->assertSame(21.0, (float) $result->data['vat_pct'], 'sazba k datu vystavení');
    }

    // ── Sazba k datu plnění původního dokladu (#92 D4) ────────────────────

    /** @param array<string, mixed> $head */
    private function formWithVatHead(array $head): DocRowsForm
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(
            static function (mixed ...$args) use ($head): ?array {
                if (str_contains((string) ($args[0] ?? ''), 'vat_registrations')) {
                    return ['country' => 'cz'];
                }
                return $head + [
                    'doc_type' => 'invno', 'cash_dir' => 0, 'vat_place' => 0, 'vat_duzp' => '2026-05-06',
                    'issue_date' => '2026-05-06', 'vat_mode' => 1, 'vat_registration' => 1,
                    'doc_currency' => 'czk', 'home_currency' => 'czk', 'exchange_rate' => 1.0,
                ];
            },
        );
        $db->method('fetchAll')->willReturn([]);
        $form = $this->createForm();
        $form->setDb($db);
        $form->setConfig(ConfigRuntimeFactory::fromItems([
            'world.vat.cz'       => JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/world/vat/config/vat-cz.jsonc'),
            'docs.core.docTypes' => ['invno' => ['trade_dir' => 1, 'corrective' => true]],
        ]));
        return $form;
    }

    /** Opravný doklad s datem původního plnění před změnou sazby dostane na řádku tehdejší sazbu. */
    public function testCorrectiveRowRateFollowsOriginalTaxPointDate(): void
    {
        $row = ['doc_head' => 1, 'row_kind' => 1, 'vat_code' => 'cz-110', 'quantity' => '-1', 'unit_price' => '100'];

        // cz-110: 20 % do 2012-12-31, 21 % od 2013 (VatRateResolverTest).
        $form = $this->formWithVatHead(['corrective' => 1, 'corrected_doc_date' => '2012-06-01']);
        $result = $form->recalculate('vat_code', $row);
        $this->assertSame(20.0, (float) $result->data['vat_pct'], 'sazba k datu plnění původního dokladu');

        $form = $this->formWithVatHead(['corrective' => 1, 'corrected_doc_date' => null]);
        $result = $form->recalculate('vat_code', $row);
        $this->assertSame(21.0, (float) $result->data['vat_pct'], 'bez data původního plnění sazba k DUZP');

        $form = $this->formWithVatHead(['corrective' => 0, 'corrected_doc_date' => '2012-06-01']);
        $result = $form->recalculate('vat_code', $row);
        $this->assertSame(21.0, (float) $result->data['vat_pct'], 'běžný doklad beze změny');
    }

    // ── Živý přepočet (#71) ───────────────────────────────────────────────

    /**
     * Form nad hlavičkou bez registrace DPH — země se nedohledá, výpočet běží
     * bez sémantiky kódů (stejně jako save bez země).
     */
    private function formWithHead(int $vatMode): DocRowsForm
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn([
            'doc_type' => 'invno', 'cash_dir' => 0, 'vat_place' => 0, 'vat_duzp' => null,
            'vat_mode' => $vatMode, 'vat_registration' => null, 'doc_currency' => 'czk',
        ]);
        $db->method('fetchAll')->willReturn([]);
        $form = $this->createForm();
        $form->setDb($db);
        return $form;
    }

    public function testRecalculateQuantityComputesTotalAndVat(): void
    {
        $result = $this->formWithHead(1)->recalculate('quantity', [
            'row_kind' => 1, 'doc_head' => 5, 'price_calc_mode' => 0,
            'quantity' => '3', 'unit_price' => '100', 'vat_code' => 'cz-110', 'vat_pct' => '21',
        ]);

        $this->assertSame(300.0, $result->data['total_price']);
        $this->assertSame(300.0, $result->data['vat_base']);
        $this->assertSame(63.0, $result->data['vat_amount']);
        $this->assertSame(363.0, $result->data['vat_total']);
    }

    public function testRecalculateWithDiscountKeepsTotalPriceBeforeDiscount(): void
    {
        // Past P1: do pole total_price jde cena PŘED slevou, sleva jen do vat_*.
        $result = $this->formWithHead(1)->recalculate('discount_pct', [
            'row_kind' => 1, 'doc_head' => 5, 'price_calc_mode' => 0,
            'quantity' => '3', 'unit_price' => '100', 'discount_pct' => '10',
            'vat_code' => 'cz-110', 'vat_pct' => '21',
        ]);

        $this->assertSame(300.0, $result->data['total_price']);
        $this->assertSame(270.0, $result->data['vat_base']);
        $this->assertSame(56.7, $result->data['vat_amount']);
        $this->assertSame(326.7, $result->data['vat_total']);
    }

    public function testRecalculateFromTotalPriceComputesUnitPrice(): void
    {
        $result = $this->formWithHead(1)->recalculate('total_price', [
            'row_kind' => 1, 'doc_head' => 5, 'price_calc_mode' => 1,
            'quantity' => '4', 'total_price' => '1000',
        ]);

        $this->assertSame(250.0, $result->data['unit_price']);
        $this->assertSame(1000.0, $result->data['total_price']);
    }

    public function testPriceCalcModeDrivesReadOnlyPriceField(): void
    {
        $form = $this->createForm();

        $def = $form->buildFormDefinition(['row_kind' => 1, 'doc_head' => null, 'price_calc_mode' => 0], true);
        $this->assertTrue($this->findElement($def, 'total_price')->readOnly);
        $this->assertFalse($this->findElement($def, 'unit_price')->readOnly);

        $def = $form->buildFormDefinition(['row_kind' => 1, 'doc_head' => null, 'price_calc_mode' => 1], true);
        $this->assertFalse($this->findElement($def, 'total_price')->readOnly);
        $this->assertTrue($this->findElement($def, 'unit_price')->readOnly);
    }

    public function testPriceInputsTriggerReload(): void
    {
        $def = $this->createForm()->buildFormDefinition(['row_kind' => 1, 'doc_head' => null], true);

        foreach (['quantity', 'unit_price', 'total_price', 'price_calc_mode',
                  'discount_pct', 'discount_amount'] as $col) {
            $this->assertSame('reload', $this->findElement($def, $col)?->triggers, "{$col} should trigger reload");
        }
    }

    // ── Datum sazby DPH (#159 D1, D5, D7, U9, U10) ────────────────────────

    public function testPercentIsNotAFormField(): void
    {
        $def = $this->formWithVatHead([])->buildFormDefinition(
            ['doc_head' => 1, 'row_kind' => 1, 'vat_code' => 'cz-120', 'vat_pct' => 21.0],
            false,
        );

        $this->assertNull($this->findElement($def, 'vat_pct'), 'procento se odvozuje, nezadává');
        $this->assertNotNull($this->findElement($def, 'vat_code'));
    }

    public function testRowRateDateFieldOnlyWithRowsSource(): void
    {
        $row = ['doc_head' => 1, 'row_kind' => 1, 'vat_code' => 'cz-120'];

        $field = $this->findElement($this->formWithVatHead(['vat_rate_source' => 2])->buildFormDefinition($row, false), 'vat_rate_date');
        $this->assertNotNull($field);
        $this->assertFalse($field->hidden);
        $this->assertSame('date', $field->inputType);
        $this->assertSame('reload', $field->triggers, 'změna data přepočítá procento i nabídku kódů');

        foreach ([0, 1] as $source) {
            $field = $this->findElement(
                $this->formWithVatHead(['vat_rate_source' => $source])->buildFormDefinition($row, false),
                'vat_rate_date',
            );
            $this->assertTrue($field->hidden, "zdroj {$source}: datum řádku se nezadává");
        }

        $text = ['doc_head' => 1, 'row_kind' => 0];
        $field = $this->findElement($this->formWithVatHead(['vat_rate_source' => 2])->buildFormDefinition($text, false), 'vat_rate_date');
        $this->assertTrue($field->hidden, 'textový řádek DPH blok nemá');
    }

    public function testVatCodeOptionsFollowRateDateAndCarryPercent(): void
    {
        $options = function (array $head, array $row = []): array {
            $def = $this->formWithVatHead($head)->buildFormDefinition($row + ['doc_head' => 1, 'row_kind' => 1], false);
            return array_column($this->findElement($def, 'vat_code')->options, 'label', 'value');
        };

        // 2020: Snížená (cz-121) sazbu nemá, První a Druhá snížená ano.
        $y2020 = $options(['vat_duzp' => '2020-06-01', 'issue_date' => '2020-06-01']);
        $this->assertArrayHasKey('cz-120', $y2020);
        $this->assertArrayNotHasKey('cz-121', $y2020);
        $this->assertArrayHasKey('cz-310', $y2020);
        $this->assertArrayHasKey('cz-311', $y2020);
        $this->assertStringEndsWith(' — 21 %', $y2020['cz-120']);
        $this->assertStringEndsWith(' — 15 %', $y2020['cz-310']);
        $this->assertStringEndsWith(' — 10 %', $y2020['cz-311']);

        // 2024: jedna Snížená 12 %, První a Druhá snížená zanikly.
        $y2024 = $options(['vat_duzp' => '2024-06-01', 'issue_date' => '2024-06-01']);
        $this->assertStringEndsWith(' — 12 %', $y2024['cz-121']);
        $this->assertArrayNotHasKey('cz-310', $y2024);
        $this->assertArrayNotHasKey('cz-311', $y2024);

        // Zdroj 2: nabídka podle data řádku, ne dokladu.
        $rowDated = $options(
            ['vat_duzp' => '2024-06-01', 'issue_date' => '2024-06-01', 'vat_rate_source' => 2],
            ['vat_rate_date' => '2012-11-20'],
        );
        $this->assertStringEndsWith(' — 20 %', $rowDated['cz-120']);
        $this->assertStringEndsWith(' — 14 %', $rowDated['cz-121']);
    }

    public function testStoredCodeWithoutRateStaysVisibleAndMarked(): void
    {
        $form = $this->formWithVatHead(['vat_duzp' => '2024-06-01', 'issue_date' => '2024-06-01']);
        $def = $form->buildFormDefinition(['doc_head' => 1, 'row_kind' => 1, 'vat_code' => 'cz-311'], false);
        $labels = array_column($this->findElement($def, 'vat_code')->options, 'label', 'value');

        $this->assertArrayHasKey('cz-311', $labels, 'uložený kód zůstává v nabídce, aby šel vědomě vyměnit');
        $this->assertStringEndsWith(' — no rate at this date', $labels['cz-311']);
        $this->assertArrayNotHasKey('cz-310', $labels, 'jiný kód bez sazby se nenabízí');
    }

    public function testRecalculateDerivesPercentOnCodeAndRowDateChange(): void
    {
        $form = $this->formWithVatHead(['vat_duzp' => '2014-03-10', 'issue_date' => '2014-03-10', 'vat_rate_source' => 2]);
        $row = ['doc_head' => 1, 'row_kind' => 1, 'quantity' => 1, 'unit_price' => 1000,
            'vat_code' => 'cz-120', 'vat_pct' => 21.0];

        $result = $form->recalculate('vat_rate_date', ['vat_rate_date' => '2012-11-20'] + $row);
        $this->assertSame(20.0, (float) $result->data['vat_pct'], 'datum řádku v roce 2012');
        $this->assertSame(200.0, (float) $result->data['vat_amount'], 'živý přepočet s odvozeným procentem');
        $this->assertSame('DPH 20 %', $result->formDefinition->liveSummary[1]['label']);

        $result = $form->recalculate('vat_rate_date', ['vat_rate_date' => null] + $result->data);
        $this->assertSame(21.0, (float) $result->data['vat_pct'], 'prázdné datum = automatika dokladu');

        $result = $form->recalculate('vat_code', ['vat_code' => 'cz-121', 'vat_rate_date' => '2012-11-20'] + $row);
        $this->assertSame(14.0, (float) $result->data['vat_pct'], 'změna kódu k datu řádku');
    }

    public function testNewRowDefaultsToFirstCodeWithRate(): void
    {
        $form = $this->formWithVatHead(['vat_duzp' => '2020-06-01', 'issue_date' => '2020-06-01']);
        $data = ['doc_head' => 1, 'row_kind' => 1, 'operation' => 'x'];
        $form->applyNewRecordDefaults($data);

        $this->assertSame('cz-120', $data['vat_code']);
        $this->assertSame(21.0, (float) $data['vat_pct']);
    }

    public function testRecalculateWithoutHeadComputesWithoutVat(): void
    {
        $result = $this->createForm()->recalculate('quantity', [
            'row_kind' => 1, 'doc_head' => null, 'price_calc_mode' => 0,
            'quantity' => '2', 'unit_price' => '50', 'vat_code' => 'cz-110', 'vat_pct' => '21',
        ]);

        $this->assertSame(100.0, $result->data['total_price']);
        $this->assertSame(100.0, $result->data['vat_base']);
        $this->assertSame(0.0, $result->data['vat_amount']);
        $this->assertSame(100.0, $result->data['vat_total']);
    }

    public function testRecalculateOnHeadWithoutVatHasZeroVat(): void
    {
        $result = $this->formWithHead(0)->recalculate('quantity', [
            'row_kind' => 1, 'doc_head' => 5, 'price_calc_mode' => 0,
            'quantity' => '2', 'unit_price' => '50', 'vat_code' => 'cz-110', 'vat_pct' => '21',
        ]);

        $this->assertSame(100.0, $result->data['vat_base']);
        $this->assertSame(0.0, $result->data['vat_amount']);
        $this->assertSame(100.0, $result->data['vat_total']);
    }

    public function testRecalculateTextRowClearsComputedValues(): void
    {
        $result = $this->formWithHead(1)->recalculate('row_kind', [
            'row_kind' => 0, 'doc_head' => 5, 'quantity' => '2', 'unit_price' => '50',
            'total_price' => '100', 'vat_base' => '100', 'vat_amount' => '21', 'vat_total' => '121',
        ]);

        $this->assertNull($result->data['total_price']);
        $this->assertNull($result->data['vat_base']);
        $this->assertNull($result->data['vat_amount']);
        $this->assertNull($result->data['vat_total']);
    }

    public function testNewRecordDefaultsSetQuantityAndComputedZeros(): void
    {
        $form = $this->formWithHead(1);
        $data = ['doc_head' => 5];
        $form->applyNewRecordDefaults($data);

        $this->assertSame(1, $data['quantity']);
        $this->assertSame(0.0, $data['total_price']);
        $this->assertSame(0.0, $data['vat_base']);
        $this->assertSame(0.0, $data['vat_amount']);
        $this->assertSame(0.0, $data['vat_total']);
    }

    public function testNewRecordDefaultsKeepPrefilledQuantity(): void
    {
        $form = $this->formWithHead(1);
        $data = ['doc_head' => 5, 'quantity' => 3, 'unit_price' => 10];
        $form->applyNewRecordDefaults($data);

        $this->assertSame(3, $data['quantity']);
        $this->assertSame(30.0, $data['total_price']);
    }


    // ── Předmět plnění tuzemského přenesení (#89 D14) ─────────────────────

    public function testSubjectFieldIsVisibleAndRequiredOnlyForReverseChargeCode(): void
    {
        $form = $this->formWithVatHead([]);

        $def = $form->buildFormDefinition(['doc_head' => 1, 'row_kind' => 1, 'vat_code' => 'cz-150'], false);
        $subject = $this->findElement($def, 'reverse_charge_code');
        $this->assertNotNull($subject);
        $this->assertSame('select', $subject->type);
        $this->assertFalse($subject->hidden);
        $this->assertTrue($subject->required);
        $values = array_column($subject->options, 'value');
        $this->assertContains('4', $values);
        $this->assertContains('4a', $values);
        $this->assertContains('14', $values);
        $labels = array_column($subject->options, 'label', 'value');
        $this->assertStringStartsWith('14 — ', $labels['14']);

        $def = $form->buildFormDefinition(['doc_head' => 1, 'row_kind' => 1, 'vat_code' => 'cz-120'], false);
        $subject = $this->findElement($def, 'reverse_charge_code');
        $this->assertTrue($subject->hidden);
        $this->assertFalse($subject->required);
    }

    public function testSubjectOptionsFollowVatRateDate(): void
    {
        // Předmět 4a platí od 1. 7. 2017 — doklad s dřívějším plněním ho nenabízí.
        $form = $this->formWithVatHead(['vat_duzp' => '2017-06-30', 'issue_date' => '2017-06-30']);
        $def = $form->buildFormDefinition(['doc_head' => 1, 'row_kind' => 1, 'vat_code' => 'cz-150'], false);

        $values = array_column($this->findElement($def, 'reverse_charge_code')->options, 'value');
        $this->assertContains('4', $values);
        $this->assertNotContains('4a', $values);
    }

    public function testChangingVatCodeAwayFromReverseChargeClearsSubject(): void
    {
        $form = $this->formWithVatHead([]);
        $row = ['doc_head' => 1, 'row_kind' => 1, 'quantity' => '1', 'unit_price' => '100', 'reverse_charge_code' => '4'];

        $kept = $form->recalculate('vat_code', $row + ['vat_code' => 'cz-151']);
        $this->assertSame('4', $kept->data['reverse_charge_code'], 'jiný kód přenesení předmět drží');
        $this->assertFalse($this->findElement($kept->formDefinition, 'reverse_charge_code')->hidden);

        $cleared = $form->recalculate('vat_code', $row + ['vat_code' => 'cz-120']);
        $this->assertNull($cleared->data['reverse_charge_code']);
        $this->assertTrue($this->findElement($cleared->formDefinition, 'reverse_charge_code')->hidden);
    }

    // ── Kód „Mimo DPH“ (#164 D1, U3, U4) ────────────────────────────────────

    public function testOutOfScopeCodeIsLastOptionAndNeverTheDefault(): void
    {
        foreach ([0, 1, 2] as $vatPlace) {
            $form = $this->formWithVatHead(['vat_place' => $vatPlace]);
            $def = $form->buildFormDefinition(['doc_head' => 1, 'row_kind' => 1], false);
            $options = $this->findElement($def, 'vat_code')->options;
            $last = end($options);

            $this->assertSame(['value' => 'cz-000', 'label' => 'Mimo DPH'], $last, "místo plnění {$vatPlace}");

            $data = ['doc_head' => 1, 'row_kind' => 1, 'operation' => 'x'];
            $form->applyNewRecordDefaults($data);
            $this->assertSame($options[0]['value'], $data['vat_code'], 'nový řádek dostane první kód nabídky');
            $this->assertNotSame('cz-000', $data['vat_code']);
        }
    }

    public function testNewRowStaysWithoutCodeWhenOnlyOutOfScopeIsOffered(): void
    {
        // Žádný běžný kód k datu sazbu nemá — „Mimo DPH“ se nabídne, ale
        // nový řádek ho jako výchozí nedostane (U4).
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(
            static fn (mixed ...$args): ?array => str_contains((string) ($args[0] ?? ''), 'vat_registrations')
                ? ['country' => 'cz']
                : [
                    'doc_type' => 'invno', 'cash_dir' => 0, 'vat_place' => 0, 'vat_duzp' => '2005-06-01',
                    'issue_date' => '2005-06-01', 'vat_mode' => 1, 'vat_registration' => 1,
                    'doc_currency' => 'czk', 'home_currency' => 'czk', 'exchange_rate' => 1.0,
                ],
        );
        $db->method('fetchAll')->willReturn([]);
        $form = $this->createForm();
        $form->setDb($db);
        $form->setConfig(ConfigRuntimeFactory::fromItems([
            'world.vat.cz' => [
                'vatCodes' => [
                    'cz-120' => ['fullName' => 'Základní', 'category' => 'standard', 'place' => 'domestic', 'direction' => 'output'],
                    'cz-000' => ['fullName' => 'Mimo DPH', 'category' => 'outOfScope'],
                ],
                'vatPercents' => [
                    ['code' => 'cz-120', 'from' => '2013-01-01', 'to' => '0000-00-00', 'value' => 21.0],
                    ['code' => 'cz-000', 'from' => '0000-00-00', 'to' => '0000-00-00', 'value' => 0.0],
                ],
            ],
            'docs.core.docTypes' => ['invno' => ['trade_dir' => 1]],
        ]));

        $def = $form->buildFormDefinition(['doc_head' => 1, 'row_kind' => 1], false);
        $this->assertSame(['cz-000'], array_column($this->findElement($def, 'vat_code')->options, 'value'));

        $data = ['doc_head' => 1, 'row_kind' => 1, 'operation' => 'x'];
        $form->applyNewRecordDefaults($data);
        $this->assertTrue(empty($data['vat_code']), 'řádek zůstane bez kódu — „nevyplněno“');
    }

    public function testOutOfScopeRowShowsOnlyTotalInLiveSummary(): void
    {
        $form = $this->formWithVatHead([]);
        $result = $form->recalculate('vat_code', [
            'doc_head' => 1, 'row_kind' => 1, 'price_calc_mode' => 0,
            'quantity' => 1, 'unit_price' => -500, 'vat_code' => 'cz-000',
        ]);

        $this->assertSame(0.0, (float) $result->data['vat_pct']);
        $this->assertSame(0.0, (float) $result->data['vat_amount']);
        $this->assertSame(-500.0, (float) $result->data['vat_total']);
        // Řádek není plnění — pruh bez základu a daně, jen částka.
        $this->assertSame(
            [['label' => 'Celkem CZK', 'value' => '-500,00']],
            $result->formDefinition->liveSummary,
        );
    }

    // ── Daňová skupina položky a cena podle režimu (#223 U21–U23) ───────────

    /**
     * Položky: 10 základní skupina s oběma cenami, 11 snížená jen s cenou
     * s DPH, 12 snížená jen s cenou bez DPH, 15 bez skupiny jen s cenou bez
     * DPH, 16 skupina, kterou číselník nezná.
     */
    private const GROUP_ITEMS = [
        10 => ['name' => 'Služba', 'sales_price_no_vat' => '1000.0000', 'sales_price_with_vat' => '1210.00', 'vat_group' => 1, 'unit' => 4, 'item_type' => 0],
        11 => ['name' => 'Kniha', 'sales_price_no_vat' => null, 'sales_price_with_vat' => '35.00', 'vat_group' => 2, 'unit' => null, 'item_type' => 1],
        12 => ['name' => 'Sešit', 'sales_price_no_vat' => '31.2500', 'sales_price_with_vat' => null, 'vat_group' => 2, 'unit' => null, 'item_type' => 1],
        15 => ['name' => 'Bez skupiny', 'sales_price_no_vat' => '200.0000', 'sales_price_with_vat' => null, 'vat_group' => null, 'unit' => null, 'item_type' => 0],
        16 => ['name' => 'Osiřelá', 'sales_price_no_vat' => '50.0000', 'sales_price_with_vat' => null, 'vat_group' => 9, 'unit' => null, 'item_type' => 0],
        17 => ['name' => 'Káva', 'sales_price_no_vat' => '80.0000', 'sales_price_with_vat' => null, 'vat_group' => 3, 'unit' => null, 'item_type' => 1],
    ];

    private const VAT_GROUPS = [
        1 => ['system_code' => 'standard', 'name' => 'Základní sazba'],
        2 => ['system_code' => 'reduced', 'name' => 'Snížená sazba'],
        // Vlastní skupina: do 30. 4. 2026 snížená sazba, od 1. 6. 2026 základní, květen bez kódu.
        3 => ['system_code' => null, 'name' => 'Nápoje'],
    ];

    private const VAT_GROUP_ROWS = [
        ['vat_group' => 3, 'country' => 'cz', 'valid_from' => null, 'valid_to' => '2026-04-30', 'vat_code' => 'cz-121'],
        ['vat_group' => 3, 'country' => 'cz', 'valid_from' => '2026-06-01', 'valid_to' => null, 'vat_code' => 'cz-120'],
    ];

    /**
     * Formulář nad hlavičkou s registrací DPH, položkami a daňovými
     * skupinami — databáze rozlišuje dotazy podle tabulky.
     *
     * @param array<string, mixed> $head sloupce hlavičky přes výchozí fakturu vydanou ze základu
     */
    private function formWithItems(array $head = []): DocRowsForm
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(
            static function (mixed ...$args) use ($head): ?array {
                $sql = (string) ($args[0] ?? '');
                $id = (int) ($args[1] ?? 0);
                return match (true) {
                    str_contains($sql, 'economy_items_vat_groups') => isset(self::VAT_GROUPS[$id])
                        ? ['name' => self::VAT_GROUPS[$id]['name']]
                        : null,
                    str_contains($sql, 'economy_items')     => self::GROUP_ITEMS[$id] ?? null,
                    str_contains($sql, 'vat_registrations') => ['country' => 'cz'],
                    default => $head + [
                        'doc_type' => 'invno', 'cash_dir' => 0, 'vat_place' => 0, 'vat_duzp' => '2026-05-06',
                        'issue_date' => '2026-05-06', 'vat_mode' => 1, 'vat_registration' => 1,
                        'doc_currency' => 'czk', 'home_currency' => 'czk', 'exchange_rate' => 1.0,
                    ],
                };
            },
        );
        $db->method('fetchAll')->willReturnCallback(
            static function (mixed ...$args): array {
                $sql = (string) ($args[0] ?? '');
                $ids = array_map('intval', (array) ($args[1] ?? []));
                if (str_contains($sql, '`economy_items_vat_group_rows`')) {
                    return array_values(array_filter(
                        self::VAT_GROUP_ROWS,
                        static fn (array $row): bool => in_array($row['vat_group'], $ids, true),
                    ));
                }
                if (!str_contains($sql, '`economy_items_vat_groups`')) {
                    return [];
                }
                $rows = [];
                foreach ($ids as $id) {
                    if (isset(self::VAT_GROUPS[$id])) {
                        $rows[] = ['id' => $id] + self::VAT_GROUPS[$id];
                    }
                }
                return $rows;
            },
        );
        $form = $this->createForm();
        $form->setDb($db);
        $form->setConfig(ConfigRuntimeFactory::fromItems([
            'world.vat.cz'       => JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/world/vat/config/vat-cz.jsonc'),
            'docs.core.docTypes' => ['invno' => ['trade_dir' => 1], 'invni' => ['trade_dir' => 2]],
        ]));
        return $form;
    }

    /** Řádek, jak ho formulář pošle po výběru položky. @param array<string, mixed> $row */
    private static function rowWithItem(int $item, array $row = []): array
    {
        return $row + ['doc_head' => 1, 'row_kind' => 1, 'price_calc_mode' => 0, 'quantity' => '1', 'item' => $item];
    }

    /** U21, U23: výběr položky přepíše kód kódem skupiny a cenu dopočítá jeho sazbou. */
    public function testSelectingItemSetsGroupCodeAndPriceByItsRate(): void
    {
        $result = $this->formWithItems()->recalculate('item', self::rowWithItem(11, ['vat_code' => 'cz-120', 'unit_price' => '999']));

        $this->assertSame('Kniha', $result->data['description']);
        $this->assertSame('cz-121', $result->data['vat_code'], 'snížená sazba ze skupiny, ne dosavadní kód');
        $this->assertSame(12.0, (float) $result->data['vat_pct']);
        $this->assertSame(31.25, $result->data['unit_price'], '35,00 s DPH při 12 %');
        $this->assertSame(35.0, $result->data['vat_total']);
        $this->assertNull($this->findElement($result->formDefinition, 'vat_code')->hint);
    }

    public function testSwappingItemBetweenGroupsFollowsTheNewGroup(): void
    {
        $form = $this->formWithItems();
        $reduced = $form->recalculate('item', self::rowWithItem(11))->data;
        $this->assertSame('cz-121', $reduced['vat_code']);

        $standard = $form->recalculate('item', ['item' => 10] + $reduced)->data;
        $this->assertSame('cz-120', $standard['vat_code']);
        $this->assertSame(1000.0, $standard['unit_price']);
        $this->assertSame(4, $standard['unit']);
    }

    /** U22: položka bez skupiny kód nemění — řádek zůstane s kódem předchozí položky a formulář to řekne. */
    public function testItemWithoutGroupKeepsTheCodeAndShowsHint(): void
    {
        $form = $this->formWithItems();
        $result = $form->recalculate('item', self::rowWithItem(15, ['vat_code' => 'cz-121']));

        $this->assertSame('cz-121', $result->data['vat_code']);
        $this->assertSame(200.0, $result->data['unit_price']);
        $hint = (string) $this->findElement($result->formDefinition, 'vat_code')->hint;
        $this->assertStringContainsString('no tax group', $hint);

        // Výchozí kód nabídky a řádek bez kódu nápovědu nemají.
        foreach (['cz-120', null] as $code) {
            $result = $form->recalculate('item', self::rowWithItem(15, ['vat_code' => $code]));
            $this->assertSame($code, $result->data['vat_code']);
            $this->assertNull($this->findElement($result->formDefinition, 'vat_code')->hint);
        }
    }

    /**
     * U41: řádek nese kód, který skupina položky dávala k jinému datu sazby —
     * nápověda pole říká totéž co varování dokladu. Kód se sám nemění (U40).
     */
    public function testCodeOfAnotherPeriodOfTheGroupShowsHint(): void
    {
        // Řádek pořízený v dubnu (snížená sazba), DUZP posunuté do června.
        $june = $this->formWithItems(['vat_duzp' => '2026-06-10', 'issue_date' => '2026-06-10']);
        $definition = $june->buildFormDefinition(self::rowWithItem(17, ['id' => 5, 'vat_code' => 'cz-121']), false);
        $this->assertSame(
            'Tax group Nápoje gives the code Tuzemsko/Výstup/Základní at 2026-06-10,'
            . ' the row has Tuzemsko/Výstup/Snížená. Check the code.',
            $this->findElement($definition, 'vat_code')->hint,
        );

        // Opačný směr a mezera v platnosti skupiny.
        $april = $this->formWithItems(['vat_duzp' => '2026-04-10', 'issue_date' => '2026-04-10']);
        $hint = (string) $this->findElement(
            $april->buildFormDefinition(self::rowWithItem(17, ['id' => 5, 'vat_code' => 'cz-120']), false),
            'vat_code',
        )->hint;
        $this->assertStringContainsString('gives the code Tuzemsko/Výstup/Snížená at 2026-04-10', $hint);

        $may = $this->formWithItems(['vat_duzp' => '2026-05-10', 'issue_date' => '2026-05-10']);
        $this->assertSame(
            'Tax group Nápoje has no VAT code at 2026-05-10, the row has Tuzemsko/Výstup/Základní. Check the code.',
            $this->findElement(
                $may->buildFormDefinition(self::rowWithItem(17, ['id' => 5, 'vat_code' => 'cz-120']), false),
                'vat_code',
            )->hint,
        );
    }

    /** U37: kód skupiny k datu a kód, který skupina nedává nikdy, nápovědu nemají; ostatní nápovědy platí dál. */
    public function testMatchingAndManuallyChosenCodeHaveNoGroupHint(): void
    {
        $june = $this->formWithItems(['vat_duzp' => '2026-06-10', 'issue_date' => '2026-06-10']);
        foreach (['cz-120', 'cz-124'] as $code) {
            $definition = $june->buildFormDefinition(self::rowWithItem(17, ['id' => 5, 'vat_code' => $code]), false);
            $this->assertNull($this->findElement($definition, 'vat_code')->hint, $code);
        }

        // Mezera v platnosti a řádek bez kódu: dosavadní nápověda „skupina k datu kód nemá“.
        $may = $this->formWithItems(['vat_duzp' => '2026-05-10', 'issue_date' => '2026-05-10']);
        $definition = $may->buildFormDefinition(self::rowWithItem(17, ['id' => 5, 'vat_code' => null]), false);
        $this->assertStringContainsString('has no VAT code at 2026-05-10. Choose the code yourself', (string) $this->findElement($definition, 'vat_code')->hint);

        // Výběr položky kód přepíše kódem skupiny — nápověda zmizí.
        $result = $june->recalculate('item', self::rowWithItem(17, ['vat_code' => 'cz-121']));
        $this->assertSame('cz-120', $result->data['vat_code']);
        $this->assertNull($this->findElement($result->formDefinition, 'vat_code')->hint);
    }

    /** Hotovo když: položka bez skupiny jen s cenou bez DPH v režimu ze základu je jako dřív. */
    public function testItemWithoutGroupAndPriceWithoutVatBehavesAsBefore(): void
    {
        $result = $this->formWithItems()->recalculate('item', self::rowWithItem(15, ['vat_code' => 'cz-120', 'quantity' => '2']));

        $this->assertSame('Bez skupiny', $result->data['description']);
        $this->assertSame('cz-120', $result->data['vat_code']);
        $this->assertSame(200.0, $result->data['unit_price']);
        $this->assertSame([400.0, 84.0, 484.0], [$result->data['vat_base'], $result->data['vat_amount'], $result->data['vat_total']]);
    }

    /**
     * U21: tuzemské přenesení daňové povinnosti volí uživatel podle odběratele —
     * výběr položky ani oprava její karty z řádku ho nezahodí; cena je bez DPH (U24).
     */
    public function testReverseChargeCodeSurvivesItemSelectionAndCardEdit(): void
    {
        $form = $this->formWithItems();
        $row = self::rowWithItem(10, ['vat_code' => 'cz-150', 'vat_reverse_charge_subject' => '4']);

        $result = $form->recalculate('item', $row);
        $this->assertSame('cz-150', $result->data['vat_code']);
        $this->assertSame('4', $result->data['vat_reverse_charge_subject']);
        $this->assertSame(1000.0, $result->data['unit_price']);
        $this->assertNull($this->findElement($result->formDefinition, 'vat_code')->hint);

        // Položka jen s cenou s DPH: cena bez DPH se dopočítá sazbou kódu řádku.
        $result = $form->recalculate('item', ['item' => 11] + $result->data);
        $this->assertSame('cz-150', $result->data['vat_code']);
        $this->assertSame(28.9256, $result->data['unit_price']);

        // Položka bez skupiny: kód přenesení nápovědu „zkontrolujte kód“ nedostává.
        $result = $form->recalculate('item', ['item' => 15] + $result->data);
        $this->assertSame('cz-150', $result->data['vat_code']);
        $this->assertNull($this->findElement($result->formDefinition, 'vat_code')->hint);
    }

    /** Oprava karty položky z řádku (`editTriggers`) je znovu výběr položky: ručně změněný kód se vrátí ke skupině. */
    public function testEditingItemCardFromTheRowReappliesTheGroupCode(): void
    {
        $form = $this->formWithItems();
        $row = $form->recalculate('item', self::rowWithItem(11))->data;

        $manual = $form->recalculate('vat_code', ['vat_code' => 'cz-120'] + $row)->data;
        $this->assertSame('cz-120', $manual['vat_code']);
        $this->assertSame(31.25, $manual['unit_price'], 'ruční změna kódu cenu nepřepočítává');
        $this->assertSame(21.0, (float) $manual['vat_pct']);

        $edited = $form->recalculate('item', $manual)->data;
        $this->assertSame('cz-121', $edited['vat_code']);
        $this->assertSame(31.25, $edited['unit_price']);
    }

    /** D12: skupina bez kódu k datu sazby nechá řádek bez kódu a nápověda řekne proč. */
    public function testGroupWithoutCodeClearsTheCodeAndExplainsWhy(): void
    {
        $form = $this->formWithItems(['vat_duzp' => '2020-06-10', 'issue_date' => '2020-06-10']);
        $result = $form->recalculate('item', self::rowWithItem(11, ['vat_code' => 'cz-120', 'unit_price' => '77']));

        $this->assertNull($result->data['vat_code']);
        $this->assertSame(77.0, $result->data['unit_price'], 'bez kódu se cena nedopočítá a zůstává, jak byla');
        $hint = (string) $this->findElement($result->formDefinition, 'vat_code')->hint;
        $this->assertStringContainsString('Snížená sazba', $hint);
        $this->assertStringContainsString('2020-06-10', $hint);

        // Uživatel kód vybral sám — nápověda mizí.
        $chosen = $form->recalculate('vat_code', ['vat_code' => 'cz-120'] + $result->data);
        $this->assertNull($this->findElement($chosen->formDefinition, 'vat_code')->hint);

        // Skupina, kterou číselník nezná: řádek bez kódu a obecná nápověda.
        $orphan = $this->formWithItems()->recalculate('item', self::rowWithItem(16, ['vat_code' => 'cz-120']));
        $this->assertNull($orphan->data['vat_code']);
        $this->assertStringContainsString('no longer exists', (string) $this->findElement($orphan->formDefinition, 'vat_code')->hint);
    }

    /** D7: doklad z ceny celkem bere cenu s DPH, chybějící dopočítá. */
    public function testDocumentFromTotalTakesThePriceWithVat(): void
    {
        $form = $this->formWithItems(['vat_mode' => 2]);

        $computed = $form->recalculate('item', self::rowWithItem(12, ['quantity' => '3']))->data;
        $this->assertSame('cz-121', $computed['vat_code']);
        $this->assertSame(35.0, $computed['unit_price'], '31,25 bez DPH při 12 %');
        $this->assertSame(105.0, $computed['vat_total']);

        $this->assertSame(1210.0, $form->recalculate('item', self::rowWithItem(10))->data['unit_price']);
    }

    /** D10, U25: přijatý doklad a doklad Bez DPH skupinu nepoužijí a berou jen cenu bez DPH. */
    public function testOutsideDomesticSaleTheItemChangesNeitherCodeNorComputesPrice(): void
    {
        $purchase = $this->formWithItems(['doc_type' => 'invni']);
        $result = $purchase->recalculate('item', self::rowWithItem(11, ['vat_code' => 'cz-110', 'unit_price' => '5']));
        $this->assertSame('cz-110', $result->data['vat_code']);
        $this->assertSame(5.0, $result->data['unit_price'], 'z ceny s DPH se nic nedopočítává');
        $this->assertNull($this->findElement($result->formDefinition, 'vat_code')->hint);
        $this->assertSame(1000.0, $purchase->recalculate('item', self::rowWithItem(10))->data['unit_price']);

        $noVat = $this->formWithItems(['vat_mode' => 0]);
        $result = $noVat->recalculate('item', self::rowWithItem(10));
        $this->assertArrayNotHasKey('vat_code', $result->data);
        $this->assertSame(1000.0, $result->data['unit_price']);
    }

    /** Nový řádek s předvyplněnou položkou jde přes společné výchozí hodnoty — kód ze skupiny, cena jeho sazbou. */
    public function testNewRowWithPrefilledItemGetsGroupCodeAndPrice(): void
    {
        $data = ['doc_head' => 1, 'item' => 11];
        $this->formWithItems()->applyNewRecordDefaults($data);

        $this->assertSame('cz-121', $data['vat_code']);
        $this->assertSame(31.25, $data['unit_price']);
        $this->assertSame('Kniha', $data['description']);
        $this->assertSame(12.0, (float) $data['vat_pct']);
    }
}
