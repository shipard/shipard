<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormElement;
use Shipard\Module\Docs\AccountingDocs\AccountingDocsForm;
use Shipard\Module\Docs\CashDocs\CashDocForm;
use Shipard\Module\Docs\CashRegister\CashRegisterForm;
use Shipard\Module\Docs\Core\DocsHeadsForm;
use Shipard\Module\Docs\Core\DocsHeadsFormBase;
use Shipard\Module\Docs\InvoicesIn\ReceivedInvoiceForm;
use Shipard\Module\Docs\InvoicesOut\IssuedInvoiceForm;

/**
 * Pole Druh ve formuláři dokladu (#197 D7, U1, U2, U4): viditelnost, nabídka,
 * pevný druh jen ke čtení, výchozí druh z řady a z původního dokladu.
 */
class DocsHeadsFormDocKindTest extends TestCase
{
    use DocKindsDbTrait;

    private const SERIES = [
        1 => ['doc_kind_mode' => 'fixed', 'doc_kind' => 11],
        2 => ['doc_kind_mode' => 'choose', 'doc_kind' => null],
        3 => ['doc_kind_mode' => 'none', 'doc_kind' => null],
        4 => ['doc_kind_mode' => 'choose', 'doc_kind' => 14],
    ];

    private function form(?DocsHeadsFormBase $form = null, ?array $kinds = null, array $heads = []): DocsHeadsFormBase
    {
        $form ??= new IssuedInvoiceForm('docs_core_heads');
        $form->setDb($this->kindsDb($kinds, self::SERIES, $heads));
        return $form;
    }

    private function find(FormDefinition $def, string $column): ?FormElement
    {
        foreach ($def->tabs as $tab) {
            foreach ($tab->sections as $section) {
                foreach ($section->columns as $col) {
                    foreach ($col->elements as $el) {
                        if ($el->column === $column) {
                            return $el;
                        }
                    }
                }
            }
        }
        return null;
    }

    private function kindElement(array $data, ?DocsHeadsFormBase $form = null, ?array $kinds = null): FormElement
    {
        $element = $this->find($this->form($form, $kinds)->buildFormDefinition($data, empty($data['id'])), 'doc_kind');
        $this->assertNotNull($element, 'formulář nese pole Druh');
        return $element;
    }

    /** @return iterable<string, array{DocsHeadsFormBase, string}> */
    public static function headerForms(): iterable
    {
        yield 'obecný doklad'   => [new DocsHeadsForm('docs_core_heads'), 'invno'];
        yield 'faktura vydaná'  => [new IssuedInvoiceForm('docs_core_heads'), 'invno'];
        yield 'faktura přijatá' => [new ReceivedInvoiceForm('docs_core_heads'), 'invni'];
        yield 'účetní doklad'   => [new AccountingDocsForm('docs_core_heads'), 'invno'];
        yield 'pokladní doklad' => [new CashDocForm('docs_core_heads'), 'invno'];
        yield 'prodejka'        => [new CashRegisterForm('docs_core_heads'), 'invno'];
    }

    /** Každá stavba hlavičky nese pole Druh hned za číslem dokladu a řada přepočítává. */
    #[DataProvider('headerForms')]
    public function testEveryHeaderCarriesTheKindField(DocsHeadsFormBase $form, string $docType): void
    {
        $def = $this->form($form)->buildFormDefinition(['doc_type' => $docType, 'number_series' => 2], true);

        $kind = $this->find($def, 'doc_kind');
        $this->assertNotNull($kind);
        $this->assertSame('select', $kind->type);
        $this->assertFalse($kind->hidden, 'typ má živý druh');
        $this->assertFalse($kind->readOnly);
        $this->assertSame('reload', $this->find($def, 'number_series')?->triggers);
    }

    public function testOfferHoldsLiveKindsOfTheTypeAndCurrentValue(): void
    {
        $kind = $this->kindElement(['doc_type' => 'invno', 'number_series' => 2]);
        $this->assertSame([14, 11], array_column($kind->options, 'value'));

        $kind = $this->kindElement(['id' => 5, 'doc_type' => 'invno', 'number_series' => 2, 'doc_kind' => 12]);
        $this->assertSame([14, 11, 12], array_column($kind->options, 'value'), 'archivovaná hodnota dokladu zůstává');
    }

    /** U1: typ bez živého druhu pole neukazuje — dokud doklad druh nenese. */
    public function testFieldIsHiddenForTypeWithoutLiveKinds(): void
    {
        $this->assertTrue($this->kindElement(['doc_type' => 'cash', 'number_series' => 2])->hidden);
        $this->assertTrue($this->kindElement(['doc_type' => 'invno', 'number_series' => 2], kinds: [])->hidden);
        $this->assertFalse(
            $this->kindElement(['id' => 5, 'doc_type' => 'cash', 'number_series' => 2, 'doc_kind' => 12])->hidden,
            'doklad druh nese',
        );
    }

    public function testFixedSeriesMakesTheFieldReadOnly(): void
    {
        $kind = $this->kindElement(['doc_type' => 'invno', 'number_series' => 1, 'doc_kind' => 11]);

        $this->assertFalse($kind->hidden);
        $this->assertTrue($kind->readOnly);
        $this->assertNotNull($kind->hint);
    }

    /** U1: řada bez druhu pole skrývá; doklad s druhem ho ukáže jen ke čtení. */
    public function testSeriesWithoutKindsHidesTheField(): void
    {
        $this->assertTrue($this->kindElement(['doc_type' => 'invno', 'number_series' => 3])->hidden);

        $kind = $this->kindElement(['id' => 5, 'doc_type' => 'invno', 'number_series' => 3, 'doc_kind' => 11]);
        $this->assertFalse($kind->hidden);
        $this->assertTrue($kind->readOnly);
    }

    // ── Výchozí druh nového dokladu ─────────────────────────────────────────

    public function testNewDocumentGetsKindOfTheSeries(): void
    {
        $data = ['doc_type' => 'invno', 'number_series' => 1, 'doc_kind' => ''];
        $this->form()->applyNewRecordDefaults($data);
        $this->assertSame(11, $data['doc_kind']);

        $data = ['doc_type' => 'invno', 'number_series' => 2, 'doc_kind' => ''];
        $this->form()->applyNewRecordDefaults($data);
        $this->assertTrue(empty($data['doc_kind']), 'řada bez výchozího druhu');
    }

    public function testPrefilledKindWins(): void
    {
        $data = ['doc_type' => 'invno', 'number_series' => 4, 'doc_kind' => 11];
        $this->form()->applyNewRecordDefaults($data);

        $this->assertSame(11, $data['doc_kind']);
    }

    public function testChangeOfSeriesSetsKindOfTheNewSeries(): void
    {
        $result = $this->form(new DocsHeadsForm('docs_core_heads'))
            ->recalculate('number_series', ['doc_type' => 'invno', 'number_series' => 4, 'doc_kind' => 11]);
        $this->assertSame(14, $result->data['doc_kind']);

        $result = $this->form(new DocsHeadsForm('docs_core_heads'))
            ->recalculate('number_series', ['doc_type' => 'invno', 'number_series' => 3, 'doc_kind' => 11]);
        $this->assertNull($result->data['doc_kind'], 'řada bez druhu druh maže');
    }

    public function testChangeOfSeriesOfCashDocumentSetsKindToo(): void
    {
        $result = $this->form(new CashDocForm('docs_core_heads'))
            ->recalculate('number_series', ['doc_type' => 'cash', 'number_series' => 1]);

        $this->assertSame(11, $result->data['doc_kind']);
    }

    /** U4: výběr původního dokladu přebírá jeho druh; původní doklad bez druhu nic nemění. */
    public function testCorrectedDocumentGivesItsKind(): void
    {
        $heads = [
            50 => ['doc_number' => 'FV1', 'issue_date' => '2026-01-10', 'doc_kind' => 14],
            51 => ['doc_number' => 'FV2', 'issue_date' => '2026-01-11', 'doc_kind' => null],
        ];
        $data = ['doc_type' => 'invno', 'number_series' => 1, 'corrective' => 1, 'doc_kind' => 11];

        $result = $this->form(heads: $heads)->recalculate('corrected_doc', $data + ['corrected_doc' => 50]);
        $this->assertSame(14, $result->data['doc_kind']);

        $result = $this->form(heads: $heads)->recalculate('corrected_doc', $data + ['corrected_doc' => 51]);
        $this->assertSame(11, $result->data['doc_kind']);
    }

    public function testHeaderShowsTheKind(): void
    {
        $data = [
            'id' => 5, 'doc_type' => 'invno', 'number_series' => 1, 'doc_kind' => 11,
            'customer_snapshot' => json_encode(['name' => 'Odběratel']),
        ];
        $info = $this->form()->buildHeaderInfo($data);

        $this->assertNotNull($info);
        $this->assertContains(['label' => 'Druh', 'value' => 'Členské příspěvky'], $info->info);

        $info = $this->form()->buildHeaderInfo(['doc_kind' => null] + $data);
        $this->assertNotContains('Druh', array_column($info->info, 'label'));
    }
}
