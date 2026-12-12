<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Docs;

use Shipard\Tests\Integration\Exchange\RoundTrip\FixtureUnavailable;
use Shipard\Tests\Integration\Exchange\RoundTrip\RoundTripEnvironment;
use Shipard\Tests\Integration\Exchange\RoundTrip\RoundTripFixtures as F;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Uložení z formuláře používá třídu dokumentu podle typu **uloženého**
 * záznamu (#200 D1–D3, tasks/document-class-by-stored-type.md).
 *
 * Formulář sloupec `doc_type` při úpravě neposílá (je `system`), takže
 * gateway dřív vybrala obecnou třídu dokladu: pokladní a účetní doklad bez
 * partnera šel z Konceptu do V pořádku, ale z **V opravě** už ne — uložení
 * dat ve stavu 80 spadlo na „Partner je povinný“.
 *
 * Cesta jde přes skutečný `FormController` tak, jak ji jde prohlížeč
 * ({@see \Shipard\Tests\Integration\Exchange\RoundTrip\FormPath}): otevření
 * záznamu, uložení dat, pak čistý přechod stavu.
 *
 * Test po sobě uklízí (doklady s prefixem fixtur v textu, čítače řad)
 * a běží jen nad zdrojem dat s třídou `free`.
 */
class DocumentClassByStoredTypeTest extends IntegrationTestCase
{
    use RoundTripEnvironment;

    private const HEADS = 'docs_core_heads';
    private const ROWS = 'docs_core_rows';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRoundTripEnvironment();
    }

    protected function onTearDown(): void
    {
        $this->shutdownRoundTripEnvironment();
    }

    public function testCashDocumentWithoutPartnerReturnsFromCorrectionToConfirmed(): void
    {
        try {
            $id = $this->cashDocumentWithoutPartner();
        } catch (FixtureUnavailable $e) {
            $this->markTestSkipped($e->getMessage());
        }

        $this->assertCorrectionRoundTrip($id, 'cash');
    }

    public function testNewCashDocumentGetsItsClassOnFirstSave(): void
    {
        try {
            $id = $this->cashDocumentWithoutPartner(confirm: false);
        } catch (FixtureUnavailable $e) {
            $this->markTestSkipped($e->getMessage());
        }

        // Splatnost = datum vystavení dává jen třída pokladního dokladu;
        // obecná třída by dosadila splatnost 14 dní.
        $head = $this->head($id);
        $this->assertSame(10, (int) $head['docState']);
        $this->assertNotEmpty($head['issue_date']);
        $this->assertEquals($head['issue_date'], $head['due_date'], 'splatnost pokladního dokladu už v Konceptu');
    }

    public function testAccountingDocumentWithoutPartnerReturnsFromCorrectionToConfirmed(): void
    {
        try {
            $f = $this->fixtures;
            $debit = $f->accountId('518');
            $credit = $f->accountId('321');
            $head = $this->formPath->open(self::HEADS, ['doc_type' => 'cmnbkp', 'number_series' => $f->seriesId('cmnbkp')]);
        } catch (FixtureUnavailable $e) {
            $this->markTestSkipped($e->getMessage());
        }
        $head['doc_text'] = F::PREFIX . ' účetní doklad bez partnera';
        $id = $this->formPath->save(self::HEADS, $head);
        foreach ([[$debit, 0], [$credit, 1]] as [$account, $side]) {
            $row = $this->formPath->open(self::ROWS, ['doc_head' => $id]);
            $row = $this->formPath->change(self::ROWS, $row, 'account', $account);
            $row = $this->formPath->change(self::ROWS, $row, 'acc_side', $side);
            $row = $this->formPath->change(self::ROWS, $row, 'total_price', 1000.0);
            $this->formPath->save(self::ROWS, $row);
        }
        $this->formPath->transition(self::HEADS, $id, 40);

        $this->assertCorrectionRoundTrip($id, 'cmnbkp');
    }

    public function testIssuedInvoiceInCorrectionIsValidatedByItsClassOnSave(): void
    {
        try {
            $f = $this->fixtures;
            $partner = $f->person('customer');
            $item = $f->pricedItem();
            $head = $this->formPath->open(self::HEADS, ['doc_type' => 'invno', 'number_series' => $f->seriesId('invno')]);
        } catch (FixtureUnavailable $e) {
            $this->markTestSkipped($e->getMessage());
        }
        $head = $this->formPath->change(self::HEADS, $head, 'partner', $partner);
        $id = $this->formPath->save(self::HEADS, $head);
        $this->itemRow($id, $item);
        $this->formPath->transition(self::HEADS, $id, 40);
        $this->formPath->transition(self::HEADS, $id, 80);

        // Bankovní účet hlídá jen třída vydané faktury — chyba musí přijít
        // už z uložení dat, ne až z přechodu do V pořádku.
        $data = $this->formPath->edit(self::HEADS, $id);
        $data['bank_account'] = null;
        $error = null;
        try {
            $this->formPath->save(self::HEADS, $data, $id);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        $this->assertNotNull($error, 'Uložení vydané faktury bez bankovního účtu ve stavu V opravě prošlo.');
        $this->assertStringContainsString('"field":"bank_account"', $error);
        $this->assertStringNotContainsString('document_type_mismatch', $error);
        $this->assertSame(80, (int) $this->head($id)['docState']);
    }

    /**
     * V pořádku → Opravit → V pořádku, jednou bez změny a jednou se změnou
     * textu: uložení dat ve stavu V opravě i následný přechod musí projít.
     */
    private function assertCorrectionRoundTrip(int $id, string $docType): void
    {
        $this->assertSame(40, (int) $this->head($id)['docState'], 'doklad bez partnera je poprvé V pořádku');

        foreach ([null, F::PREFIX . ' změněný text'] as $newText) {
            $this->formPath->transition(self::HEADS, $id, 80);

            $data = $this->formPath->edit(self::HEADS, $id);
            if ($newText !== null) {
                $data['doc_text'] = $newText;
            }
            $this->formPath->save(self::HEADS, $data, $id);
            $this->formPath->transition(self::HEADS, $id, 40);

            $head = $this->head($id);
            $this->assertSame(40, (int) $head['docState']);
            $this->assertSame($docType, (string) $head['doc_type']);
            $this->assertEmpty($head['partner']);
            if ($newText !== null) {
                $this->assertSame($newText, (string) $head['doc_text']);
            }
        }
    }

    /** Pokladní doklad — příjem hotově, bez partnera, jeden řádek s položkou. */
    private function cashDocumentWithoutPartner(bool $confirm = true): int
    {
        $f = $this->fixtures;
        $desk = $f->cashDeskId();
        $item = $f->pricedItem();

        $head = $this->formPath->open(self::HEADS, ['doc_type' => 'cash', 'number_series' => $f->seriesId('cash', $desk)]);
        $head = $this->formPath->change(self::HEADS, $head, 'cash_dir', 1);
        $head['doc_text'] = F::PREFIX . ' pokladní doklad bez partnera';
        $id = $this->formPath->save(self::HEADS, $head);
        if ($confirm) {
            $this->itemRow($id, $item);
            $this->formPath->transition(self::HEADS, $id, 40);
        }
        return $id;
    }

    private function itemRow(int $headId, int $item): void
    {
        $row = $this->formPath->open(self::ROWS, ['doc_head' => $headId]);
        $row = $this->formPath->change(self::ROWS, $row, 'item', $item);
        $this->formPath->save(self::ROWS, $row);
    }

    /** @return array<string, mixed> */
    private function head(int $id): array
    {
        $row = $this->db->fetchRow('SELECT * FROM [' . self::HEADS . '] WHERE [id] = %i', $id);
        $this->assertNotNull($row, "Doklad #{$id} neexistuje.");
        return $row;
    }
}
