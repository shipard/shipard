<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Docs\Core\DocsHeadsViewer;
use Shipard\Tests\Fixtures\Core\Viewer\ViewerTexts;

/**
 * Detail dokladu jako "textová faktura" (content type `document`):
 * hlavička s protistranou jako titulkem, číslem dokladu v podtitulku
 * a jen štítkem stavu mimo V pořádku (#133 D13, D14, #136 D20), strany
 * ze snapshotů / živě, řádky, DPH rekapitulace, součty (zaokrouhlení,
 * cizí měna) a skupiny příloh v `detail.attachments` (mailové zdrojové
 * od poskytovatele `attachmentGroups` modulu dokladů — deklarace se bere
 * ze skutečného `module.jsonc`, #202 U7 — + vlastní přílohy dokladu od
 * builderu, #136 D21).
 */
class DocsHeadsViewerDetailTest extends TestCase
{
    private const DOC_STATES = [
        '10' => ['stateName' => 'Koncept', 'stateStyle' => 'concept', 'mainState' => 1],
        '40' => ['stateName' => 'V pořádku', 'stateStyle' => 'done', 'mainState' => 3, 'detailBadge' => false],
    ];

    private const HEADS_TABLE = __DIR__ . '/../../../../../modules/docs/core/tables/docs_core_heads.jsonc';

    private const DOCS_CORE_MODULE = __DIR__ . '/../../../../../modules/docs/core';

    private static ?TableDefinition $headsTable = null;

    private static ?ModuleUiExtensions $docsCoreExtensions = null;

    /** Rozšíření UI modulu dokladů podle jeho skutečné deklarace — zdrojová pošta dokladu (#202 U7). */
    private static function docsCoreExtensions(): ModuleUiExtensions
    {
        return self::$docsCoreExtensions ??= ModuleUiExtensions::fromModules(
            [ModuleLoader::loadModule(self::DOCS_CORE_MODULE)],
        );
    }

    /** Reálná definice docs_core_heads (tableId 401) — builder podle ní načítá vlastní přílohy. */
    private static function headsTable(): TableDefinition
    {
        return self::$headsTable ??= TableDefinition::fromArray(JsoncParser::parseFile(self::HEADS_TABLE));
    }

    private const DOC_TYPES = [
        'invno'  => ['name' => 'Faktura vydaná', 'trade_dir' => 1, 'corrective' => true],
        'invni'  => ['name' => 'Faktura přijatá', 'trade_dir' => 2],
        'cmnbkp' => ['name' => 'Účetní doklad', 'trade_dir' => 0],
    ];

    private const PAYMENT_METHODS = [
        '1' => ['name' => 'Převodem'],
    ];

    /** Lokalizovaný katalog popisků vieweru (kompilace konfigurace dává `name` v jazyce rozhraní). */
    private const VIEWER_LABELS = [
        'vatRates.document'        => ['name' => 'k {date} — vlastní datum dokladu'],
        'vatRates.documentUnset'   => ['name' => 'vlastní datum dokladu není vyplněné'],
        'vatRates.rows'            => ['name' => 'vlastní datum na řádcích'],
        'vatRates.rowDate'         => ['name' => 'k {date}'],
        'badge.corrective'         => ['name' => 'Opravný doklad'],
        'group.correction'         => ['name' => 'Oprava'],
        'field.correctedDoc'       => ['name' => 'Původní doklad'],
        'field.correctedDocNumber' => ['name' => 'Číslo původního dokladu'],
        'field.correctedDocDate'   => ['name' => 'Datum plnění původního dokladu'],
        'field.correctionReason'   => ['name' => 'Důvod opravy'],
        'section.correctiveDocs'   => ['name' => 'Opravné doklady'],
        'action.createCorrectiveDoc' => ['name' => 'Vystavit opravný doklad'],
        'column.number'            => ['name' => 'Číslo'],
        'column.issueDate'         => ['name' => 'Vystaveno'],
        'column.amount'            => ['name' => 'Částka'],
        'column.state'             => ['name' => 'Stav'],
    ];

    /** @return array<string, mixed> výchozí hlavička dokladu pro fetchRow */
    private function baseRecord(array $overrides = []): array
    {
        return array_merge([
            'id'                => 7,
            'doc_type'          => 'invni',
            'doc_number'        => '!0000000016',
            'doc_text'          => 'testtest',
            'docState'          => 10,
            'partner'           => null,
            'partner_address'   => null,
            'bank_account'      => null,
            'vat_registration'  => null,
            'supplier_snapshot' => null,
            'customer_snapshot' => null,
            'issue_date'        => '2026-05-28',
            'due_date'          => '2026-06-11',
            'accounting_date'   => '2026-05-28',
            'vat_duzp'          => '2026-05-28',
            'doc_currency'      => 'czk',
            'home_currency'     => 'czk',
            'exchange_rate'     => null,
            'payment_method'    => 1,
            'payment_reference'   => '16',
            'specific_symbol'   => null,
            'constant_symbol'   => null,
            'total_base'        => 6000.0,
            'total_vat'         => 1260.0,
            'total_amount'      => 7260.0,
            'total_rounding'    => 0.0,
            'total_base_dom'    => 0.0,
            'total_vat_dom'     => 0.0,
            'total_amount_dom'  => 0.0,
            'partner_name'      => null,
            'corrective'        => 0,
            'corrected_doc'     => null,
            'corrected_doc_type' => null,
            'corrected_doc_number' => null,
            'corrected_doc_date' => null,
            'correction_reason' => null,
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $record               hlavička dokladu
     * @param list<array<string, mixed>> $rows           docs_core_rows
     * @param list<array<string, mixed>> $recap          docs_core_vat_recap
     * @param list<array<string, mixed>> $messages       zdrojové zprávy
     * @param array<int, list<array<string, mixed>>> $filesByMessage  message.id → přílohy zprávy (table_id 303)
     * @param list<array<string, mixed>> $docFiles       vlastní přílohy dokladu (table_id 401)
     * @param array<string, mixed> $dibiFetchMap         SQL substring → row data pro živé strany
     * @param list<array<string, mixed>> $attachmentQueries  zachycené dotazy na core_attachments_files (out)
     * @param list<array<string, mixed>> $correctiveDocs  opravné doklady původní faktury (#92 D7)
     * @param list<array<string, mixed>> $correctiveQueries zachycené dotazy na opravné doklady (out)
     */
    private function makeViewer(
        array $record,
        array $rows = [],
        array $recap = [],
        array $messages = [],
        array $filesByMessage = [],
        array $docFiles = [],
        array $dibiFetchMap = [],
        array &$attachmentQueries = [],
        array $correctiveDocs = [],
        array &$correctiveQueries = [],
    ): DocsHeadsViewer {
        $db = $this->createMock(DataSourceConnection::class);

        $db->method('fetchRow')->willReturn($record);

        $db->method('fetchAll')->willReturnCallback(
            function (string $sql, ...$params) use ($rows, $recap, $messages, $filesByMessage, $docFiles, $correctiveDocs, &$attachmentQueries, &$correctiveQueries): array {
                if (str_contains($sql, '`corrected_doc` = %i')) {
                    $correctiveQueries[] = ['sql' => $sql, 'params' => $params];
                    return $correctiveDocs;
                }
                if (str_contains($sql, 'docs_core_rows')) {
                    return $rows;
                }
                if (str_contains($sql, 'docs_core_vat_recap')) {
                    return $recap;
                }
                if (str_contains($sql, 'core_mail_incoming_messages')) {
                    return $messages;
                }
                if (str_contains($sql, 'core_attachments_files')) {
                    $attachmentQueries[] = ['sql' => $sql, 'params' => $params];
                    $tableId = (int) ($params[0] ?? 0);
                    $recordId = (int) ($params[1] ?? 0);
                    if ($tableId === 303) {
                        return $filesByMessage[$recordId] ?? [];
                    }
                    return $docFiles;
                }
                return [];
            },
        );

        // Živé sestavení stran jde přes PersonSnapshotBuilder/OwnCompanyResolver
        // nad raw Dibi spojením — namapováno přes SQL substring.
        $dibi = $this->createMock(Connection::class);
        $dibi->method('fetch')->willReturnCallback(
            function (mixed ...$args) use ($dibiFetchMap): ?Row {
                $sql = (string) $args[0];
                foreach ($dibiFetchMap as $needle => $data) {
                    if (str_contains($sql, $needle)) {
                        return $data !== null ? new Row($data) : null;
                    }
                }
                return null;
            },
        );
        $db->method('getDibiConnection')->willReturn($dibi);

        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            static fn (string $id): mixed => match ($id) {
                'docs.core.docStates'      => self::DOC_STATES,
                'docs.core.docTypes'       => self::DOC_TYPES,
                'docs.core.paymentMethods' => self::PAYMENT_METHODS,
                'docs.core.viewerLabels'   => self::VIEWER_LABELS,
                default                    => null,
            },
        );

        $viewer = new DocsHeadsViewer($db, 'docs_core_heads');
        $viewer->setConfig($config);
        $viewer->setTables(ViewerTexts::tables(['core_attachments_files']) + ['docs_core_heads' => self::headsTable()]);
        $viewer->setUiExtensions(self::docsCoreExtensions());
        return $viewer;
    }

    /** @return list<array<string, mixed>> skupiny příloh detailu (`detail.attachments.groups`) */
    private function attachmentGroups(DocsHeadsViewer $viewer, int $recordId = 7): array
    {
        $detail = $viewer->renderDetail($recordId);
        $this->assertArrayNotHasKey('attachments', $detail['tabs'][0]['content'], 'obsah dokladu přílohy nenese');
        return $detail['attachments']['groups'] ?? [];
    }

    /** @return array<string, mixed> content jediného overview tabu */
    private function detailContent(DocsHeadsViewer $viewer, int $recordId = 7): array
    {
        $detail = $viewer->renderDetail($recordId);
        $this->assertCount(1, $detail['tabs'], 'Detail má jediný tab overview');
        $this->assertSame('overview', $detail['tabs'][0]['id']);
        return $detail['tabs'][0]['content'];
    }

    // ── Hlavička ────────────────────────────────────────────────────────────

    public function testHeaderWithPartnerUsesPartnerAsTitleAndNumberInSubtitle(): void
    {
        $viewer = $this->makeViewer($this->baseRecord([
            'partner'      => 5,
            'partner_name' => 'Dodavatel s.r.o.',
            'docState'     => 40,
        ]));
        $detail = $viewer->renderDetail(7);

        // Hlavička je nad taby (generický header ViewerDetail): titulkem
        // protistrana, číslo a text v podtitulku, typ nese ikona, ne badge
        // (#133 D13, D14); V pořádku je běžný stav bez štítku (#136 D20).
        $this->assertSame('Dodavatel s.r.o.', $detail['title']);
        $this->assertSame('!0000000016 · testtest', $detail['subtitle']);
        $this->assertSame([], $detail['badges']);
        $this->assertSame('invoice-in', $detail['icon']);

        $content = $detail['tabs'][0]['content'];
        $this->assertSame('document', $content['type']);
        $this->assertArrayNotHasKey('header', $content, 'Hlavička není v contentu dokumentu');
    }

    public function testConceptCarriesStateBadge(): void
    {
        $viewer = $this->makeViewer($this->baseRecord(['docState' => 10]));

        $this->assertSame([['label' => 'Koncept', 'style' => 'concept']], $viewer->renderDetail(7)['badges']);
    }

    public function testHeaderWithoutPartnerUsesNumberAsTitle(): void
    {
        $viewer = $this->makeViewer($this->baseRecord());
        $detail = $viewer->renderDetail(7);

        $this->assertSame('!0000000016', $detail['title']);
        $this->assertSame('testtest', $detail['subtitle']);
    }

    public function testHeaderWithDanglingPartnerFkBehavesLikeNoPartner(): void
    {
        // partner_name z LEFT JOIN je null → visící FK, stejná konvence
        // jako v attachPartnerPersonId.
        $viewer = $this->makeViewer($this->baseRecord(['partner' => 5, 'partner_name' => null]));
        $detail = $viewer->renderDetail(7);

        $this->assertSame('!0000000016', $detail['title']);
        $this->assertSame('testtest', $detail['subtitle']);
    }

    public function testHeaderWithPartnerSubtitleOmitsMissingParts(): void
    {
        $withPartner = ['partner' => 5, 'partner_name' => 'Dodavatel s.r.o.'];

        $viewer = $this->makeViewer($this->baseRecord($withPartner + ['doc_text' => '']));
        $this->assertSame('!0000000016', $viewer->renderDetail(7)['subtitle']);

        $viewer = $this->makeViewer($this->baseRecord($withPartner + ['doc_number' => '']));
        $this->assertSame('testtest', $viewer->renderDetail(7)['subtitle']);

        $viewer = $this->makeViewer($this->baseRecord($withPartner + ['doc_number' => '', 'doc_text' => '']));
        $this->assertNull($viewer->renderDetail(7)['subtitle']);
    }

    public function testHeaderWithoutPartnerNumberAndTextFallsBackToDash(): void
    {
        $viewer = $this->makeViewer($this->baseRecord(['doc_number' => '', 'doc_text' => '']));
        $detail = $viewer->renderDetail(7);

        $this->assertSame('—', $detail['title']);
        $this->assertNull($detail['subtitle']);
    }

    // ── Strany ──────────────────────────────────────────────────────────────

    public function testPartiesPreferStoredSnapshots(): void
    {
        $supplier = ['name' => 'Dodavatel s.r.o.', 'company_id' => '11111111'];
        $customer = ['name' => 'My a.s.', 'company_id' => '22222222'];
        $viewer = $this->makeViewer($this->baseRecord([
            'supplier_snapshot' => json_encode($supplier),
            'customer_snapshot' => json_encode($customer),
        ]));
        $content = $this->detailContent($viewer);

        $this->assertSame($supplier, $content['supplier']);
        $this->assertSame($customer, $content['customer']);
    }

    public function testStoredSnapshotPartnerGetsPersonIdOnTradeDirSide(): void
    {
        // Regrese Task A: attachPartnerPersonId volal smazanou privátní
        // resolveTradeDir → fatal u dokladu s partnerem. invni (trade_dir 2):
        // partner = dodavatel → person_id na supplier; invno → customer.
        $supplier = ['name' => 'Dodavatel s.r.o.'];
        $customer = ['name' => 'My a.s.'];

        $viewer = $this->makeViewer($this->baseRecord([
            'partner'           => 5,
            'partner_name'      => 'Dodavatel s.r.o.',
            'supplier_snapshot' => json_encode($supplier),
            'customer_snapshot' => json_encode($customer),
        ]));
        $content = $this->detailContent($viewer);
        $this->assertSame(5, $content['supplier']['person_id']);
        $this->assertArrayNotHasKey('person_id', $content['customer']);

        $viewer = $this->makeViewer($this->baseRecord([
            'doc_type'          => 'invno',
            'partner'           => 5,
            'partner_name'      => 'My a.s.',
            'supplier_snapshot' => json_encode($supplier),
            'customer_snapshot' => json_encode($customer),
        ]));
        $content = $this->detailContent($viewer);
        $this->assertSame(5, $content['customer']['person_id']);
        $this->assertArrayNotHasKey('person_id', $content['supplier']);
    }

    public function testConceptAssemblesPartiesLive(): void
    {
        // invni (trade_dir 2): partner = dodavatel, vlastní firma = odběratel.
        $viewer = $this->makeViewer(
            $this->baseRecord(['partner' => 5]),
            dibiFetchMap: [
                'is_own'                 => ['id' => 9],
                'base_persons_persons'   => [
                    'id' => 5, 'full_name' => 'Česká Tech, s.r.o.',
                    'company_id' => '12345678', 'tax_id' => 'CZ12345678',
                ],
            ],
        );
        $content = $this->detailContent($viewer);

        // Pozn.: mock vrací stejnou osobu pro partnera i vlastní firmu —
        // podstatné je obsazení obou stran a tvar snapshotu.
        $this->assertSame('Česká Tech, s.r.o.', $content['supplier']['name']);
        $this->assertSame('12345678', $content['supplier']['company_id']);
        $this->assertSame('Česká Tech, s.r.o.', $content['customer']['name']);
    }

    public function testTypeWithoutSidesHasNoLiveParties(): void
    {
        // cmnbkp (trade_dir 0 → resolveTradeDir null): strany se živě nestaví
        // (stejně jako snapshoty), i když má hlavička partnera.
        $viewer = $this->makeViewer(
            $this->baseRecord(['doc_type' => 'cmnbkp', 'partner' => 5]),
            dibiFetchMap: [
                'is_own'               => ['id' => 9],
                'base_persons_persons' => ['id' => 5, 'full_name' => 'Partner s.r.o.'],
            ],
        );
        $content = $this->detailContent($viewer);

        $this->assertNull($content['supplier']);
        $this->assertNull($content['customer']);
    }

    public function testMissingOwnCompanyYieldsNullSideWithoutCrash(): void
    {
        // DS bez vlastní firmy (is_own dotaz vrátí null) → strana "my" je null.
        $viewer = $this->makeViewer(
            $this->baseRecord(['partner' => 5]),
            dibiFetchMap: [
                'is_own'               => null,
                'base_persons_persons' => ['id' => 5, 'full_name' => 'Partner s.r.o.'],
            ],
        );
        $content = $this->detailContent($viewer);

        $this->assertSame('Partner s.r.o.', $content['supplier']['name']);
        $this->assertNull($content['customer']);
    }

    // ── Meta, řádky, rekapitulace, součty ───────────────────────────────────

    public function testMetaIsFormattedAndLocalized(): void
    {
        $viewer = $this->makeViewer($this->baseRecord());
        $meta = $this->detailContent($viewer)['meta'];

        $this->assertSame('2026-05-28', $meta['issue_date']);
        $this->assertSame('2026-06-11', $meta['due_date']);
        $this->assertSame('CZK', $meta['currency']);
        $this->assertNull($meta['exchange_rate'], 'Kurz jen u cizí měny');
        $this->assertSame('Převodem', $meta['payment_method']);
        $this->assertSame('16', $meta['payment_reference']);
        $this->assertNull($meta['specific_symbol']);
    }

    // ── Stopa data sazby DPH (#159 U10) ──────────────────────────────────────

    public function testAutomaticRatesLeaveNoTrace(): void
    {
        $viewer = $this->makeViewer(
            $this->baseRecord(['vat_rate_source' => 0, 'vat_rate_date' => null]),
            rows: [['row_kind' => 1, 'order_pos' => 1, 'description' => 'A', 'vat_pct' => '21.00', 'vat_rate_date' => null]],
        );
        $content = $this->detailContent($viewer);

        $this->assertNull($content['meta']['vat_rates']);
        $this->assertArrayNotHasKey('vat_rate_note', $content['rows'][0]);
    }

    public function testDocumentRateDateShowsInMeta(): void
    {
        $viewer = $this->makeViewer($this->baseRecord(['vat_rate_source' => 1, 'vat_rate_date' => '2012-12-31']));
        $this->assertSame('k 2012-12-31 — vlastní datum dokladu', $this->detailContent($viewer)['meta']['vat_rates']);

        $viewer = $this->makeViewer($this->baseRecord(['vat_rate_source' => 1, 'vat_rate_date' => null]));
        $this->assertSame('vlastní datum dokladu není vyplněné', $this->detailContent($viewer)['meta']['vat_rates']);
    }

    public function testRowRateDatesShowAtRowsAndRecap(): void
    {
        $viewer = $this->makeViewer(
            $this->baseRecord(['vat_rate_source' => 2, 'vat_rate_date' => null]),
            rows: [
                ['row_kind' => 1, 'order_pos' => 1, 'description' => 'Dodávka', 'vat_pct' => '21.00', 'vat_rate_date' => null],
                ['row_kind' => 1, 'order_pos' => 2, 'description' => 'Odpočet zálohy', 'vat_pct' => '20.00',
                    'vat_rate_date' => '2012-11-20'],
            ],
            recap: [
                ['vat_pct' => '21.00', 'vat_rate_date' => null, 'base' => '5000.00', 'tax' => '1050.00', 'total' => '6050.00'],
                ['vat_pct' => '20.00', 'vat_rate_date' => '2012-11-20', 'base' => '-2000.00', 'tax' => '-400.00', 'total' => '-2400.00'],
            ],
        );
        $content = $this->detailContent($viewer);

        $this->assertSame('vlastní datum na řádcích', $content['meta']['vat_rates']);
        $this->assertArrayNotHasKey('vat_rate_note', $content['rows'][0], 'řádek bez vlastního data');
        $this->assertSame('k 2012-11-20', $content['rows'][1]['vat_rate_note']);
        $this->assertNull($content['vat_recap'][0]['rate_note']);
        $this->assertSame('k 2012-11-20', $content['vat_recap'][1]['rate_note']);
    }

    public function testRowDatesAreIgnoredOutsideRowsSource(): void
    {
        // Zbytek data v řádku (před normalizací) se mimo zdroj 2 neukazuje.
        $viewer = $this->makeViewer(
            $this->baseRecord(['vat_rate_source' => 0]),
            rows: [['row_kind' => 1, 'order_pos' => 1, 'description' => 'A', 'vat_pct' => '21.00', 'vat_rate_date' => '2012-11-20']],
        );
        $this->assertArrayNotHasKey('vat_rate_note', $this->detailContent($viewer)['rows'][0]);
    }

    // ── Opravný daňový doklad (#92 D2, D3, D7, U10) ──────────────────────────

    /** @return array<string, mixed> opravný doklad s odkazem na původní fakturu */
    private function correctiveRecord(array $overrides = []): array
    {
        return $this->baseRecord(array_merge([
            'doc_type'             => 'invno',
            'docState'             => 40,
            'partner'              => 5,
            'partner_name'         => 'Odběratel s.r.o.',
            'corrective'           => 1,
            'corrected_doc'        => 50,
            'corrected_doc_type'   => 'invno',
            'corrected_doc_number' => '126A0007',
            'corrected_doc_date'   => '2026-03-10',
            'correction_reason'    => 'Vrácené zboží',
        ], $overrides));
    }

    public function testCorrectiveDocumentHasBadgeAndCorrectionGroupWithLink(): void
    {
        $viewer = $this->makeViewer($this->correctiveRecord());
        $detail = $viewer->renderDetail(7);

        $this->assertSame([['label' => 'Opravný doklad', 'style' => 'neutral']], $detail['badges'], 'V pořádku bez štítku stavu, štítek opravy ano');

        $content = $detail['tabs'][0]['content'];
        $this->assertSame('document', $content['type'], 'bez vlastních opravných dokladů zůstává prostý doklad');
        $this->assertSame('Oprava', $content['correction']['title']);
        $this->assertSame([
            ['label' => 'Původní doklad', 'value' => '126A0007',
             'action' => ['kind' => 'open_detail', 'target' => ['viewerId' => 'docs.invoicesOut.heads', 'recordId' => 50]]],
            ['label' => 'Datum plnění původního dokladu', 'value' => '2026-03-10'],
            ['label' => 'Důvod opravy', 'value' => 'Vrácené zboží'],
        ], $content['correction']['items']);
    }

    /** Akce Vystavit opravný doklad (#92 D6, task B U7–U8): jen typ s příznakem ve stavu V pořádku. */
    public function testConfirmedIssuedInvoiceOffersCorrectiveAction(): void
    {
        $detail = $this->makeViewer($this->baseRecord(['doc_type' => 'invno', 'docState' => 40]))->renderDetail(7);

        $this->assertSame([[
            'id'      => 'createCorrectiveDoc',
            'label'   => 'Vystavit opravný doklad',
            'kind'    => 'button',
            'variant' => 'secondary',
        ]], $detail['actions'], 'bez economy.accounting jen akce opravného dokladu');
    }

    public function testCorrectiveDocumentItselfOffersCorrectiveAction(): void
    {
        $detail = $this->makeViewer($this->correctiveRecord())->renderDetail(7);

        $this->assertSame(['createCorrectiveDoc'], array_column($detail['actions'], 'id'), 'opravný doklad k opravnému dokladu je povolený (U7)');
    }

    public function testNoCorrectiveActionForDraftOrOtherType(): void
    {
        $this->assertArrayNotHasKey('actions', $this->makeViewer($this->baseRecord(['doc_type' => 'invno', 'docState' => 10]))->renderDetail(7), 'koncept');
        $this->assertArrayNotHasKey('actions', $this->makeViewer($this->baseRecord(['doc_type' => 'invni', 'docState' => 40]))->renderDetail(7), 'typ bez příznaku');
    }

    public function testCorrectiveWithoutLinkShowsNumberOnly(): void
    {
        // Souhrnný opravný doklad: jen ručně zapsané číslo, bez odkazu.
        $viewer = $this->makeViewer($this->correctiveRecord(['corrected_doc' => null, 'corrected_doc_type' => null, 'corrected_doc_number' => 'FV-2025-11']));
        $items = $this->detailContent($viewer)['correction']['items'];
        $this->assertSame(['label' => 'Číslo původního dokladu', 'value' => 'FV-2025-11'], $items[0]);
        $this->assertArrayNotHasKey('action', $items[0]);

        // Visící odkaz (původní doklad smazaný z DB) — jako bez odkazu.
        $viewer = $this->makeViewer($this->correctiveRecord(['corrected_doc_type' => null]));
        $items = $this->detailContent($viewer)['correction']['items'];
        $this->assertSame('Číslo původního dokladu', $items[0]['label']);
        $this->assertArrayNotHasKey('action', $items[0]);

        // Bez čísla i odkazu zůstává datum a důvod; prázdné hodnoty vynechá frontend.
        $viewer = $this->makeViewer($this->correctiveRecord(['corrected_doc' => null, 'corrected_doc_type' => null, 'corrected_doc_number' => null, 'corrected_doc_date' => null]));
        $items = $this->detailContent($viewer)['correction']['items'];
        $this->assertSame(['Datum plnění původního dokladu', 'Důvod opravy'], array_column($items, 'label'));
        $this->assertNull($items[0]['value']);
    }

    public function testOriginalInvoiceListsCorrectiveDocumentsAsTable(): void
    {
        $correctiveQueries = [];
        $viewer = $this->makeViewer(
            $this->baseRecord(['doc_type' => 'invno', 'docState' => 40]),
            correctiveDocs: [
                ['id' => 61, 'doc_type' => 'invno', 'doc_number' => '126A0012', 'issue_date' => '2026-04-15',
                 'total_amount' => -1210.0, 'doc_currency' => 'czk', 'docState' => 40],
                ['id' => 62, 'doc_type' => 'invno', 'doc_number' => '!0000000062', 'issue_date' => '2026-05-02',
                 'total_amount' => -500.0, 'doc_currency' => 'czk', 'docState' => 10],
            ],
            correctiveQueries: $correctiveQueries,
        );
        $detail = $viewer->renderDetail(7);

        $this->assertSame([], $detail['badges'], 'původní faktura štítek opravy nemá');
        $content = $detail['tabs'][0]['content'];
        $this->assertSame('composite', $content['type']);
        $this->assertSame(['document', 'heading', 'table'], array_column($content['blocks'], 'type'));
        $this->assertArrayNotHasKey('correction', $content['blocks'][0]);
        $this->assertSame('Opravné doklady', $content['blocks'][1]['text']);

        $table = $content['blocks'][2];
        $this->assertSame(['number', 'issue_date', 'amount', 'state'], array_column($table['columns'], 'id'));
        $this->assertTrue($table['columns'][0]['link']);
        $this->assertSame('right', $table['columns'][2]['align']);
        $this->assertSame([
            ['number' => '126A0012', 'issue_date' => '2026-04-15', 'amount' => '-1 210,00 CZK', 'state' => 'V pořádku',
             '_action' => ['kind' => 'open_detail', 'target' => ['viewerId' => 'docs.invoicesOut.heads', 'recordId' => 61]]],
            ['number' => '!0000000062', 'issue_date' => '2026-05-02', 'amount' => '-500,00 CZK', 'state' => 'Koncept',
             '_action' => ['kind' => 'open_detail', 'target' => ['viewerId' => 'docs.invoicesOut.heads', 'recordId' => 62]]],
        ], $table['rows']);

        // Storno a koš se neukazují (podle stateStyle sady stavů; zde bez nich fallback 30 a 90).
        $this->assertCount(1, $correctiveQueries);
        $this->assertStringContainsString('`corrected_doc` = %i AND `docState` NOT IN %in', $correctiveQueries[0]['sql']);
        $this->assertSame([7, [30, 90]], $correctiveQueries[0]['params']);
    }

    public function testInvoiceWithoutCorrectionsHasPlainDocumentContent(): void
    {
        $viewer = $this->makeViewer($this->baseRecord(['doc_type' => 'invno', 'docState' => 40]));
        $detail = $viewer->renderDetail(7);

        $this->assertSame([], $detail['badges']);
        $this->assertSame('document', $detail['tabs'][0]['content']['type']);
        $this->assertArrayNotHasKey('correction', $detail['tabs'][0]['content']);
    }

    public function testListRowCarriesCorrectiveBadgeOnlyWithFlag(): void
    {
        $viewer = $this->makeViewer($this->baseRecord());
        $rowData = [
            'id' => 7, 'doc_type' => 'invno', 'doc_number' => '126A0012', 'doc_text' => '', 'docState' => 40,
            'issue_date' => '2026-04-15', 'due_date' => null, 'total_amount' => -1210.0, 'doc_currency' => 'czk',
            'partner_name' => 'Odběratel s.r.o.', 'corrective' => 1,
        ];

        $row = $viewer->renderRow($rowData);
        $this->assertContains(['text' => 'Opravný doklad', 'badge' => 'neutral'], $row['t2']);
        $this->assertSame('Faktura vydaná', $row['t2'][0]['text'], 'štítek za typem dokladu');

        $row = $viewer->renderRow(['corrective' => 0] + $rowData);
        $this->assertNotContains(['text' => 'Opravný doklad', 'badge' => 'neutral'], $row['t2']);
    }

    public function testRowsIncludeTextualKindAndFormattedAmounts(): void
    {
        $viewer = $this->makeViewer(
            $this->baseRecord(),
            rows: [
                [
                    'row_kind' => 1, 'order_pos' => 1, 'description' => 'Konzultace',
                    'quantity' => '10.0000', 'unit_shortcut' => 'hod',
                    'unit_price' => '600.00', 'vat_pct' => '21.00', 'total_price' => '6000.00',
                ],
                [
                    'row_kind' => 0, 'order_pos' => 2, 'description' => 'Textová poznámka',
                    'quantity' => null, 'unit_shortcut' => null,
                    'unit_price' => null, 'vat_pct' => null, 'total_price' => null,
                ],
            ],
        );
        $rows = $this->detailContent($viewer)['rows'];

        $this->assertSame([
            'order_pos'   => 1,
            'kind'        => 1,
            'description' => 'Konzultace',
            'quantity'    => '10',
            'unit'        => 'hod',
            'unit_price'  => '600,00',
            'vat_pct'     => '21',
            'total_price' => '6 000,00',
        ], $rows[0]);

        $this->assertSame(0, $rows[1]['kind']);
        $this->assertSame('Textová poznámka', $rows[1]['description']);
        $this->assertNull($rows[1]['quantity']);
        $this->assertNull($rows[1]['total_price']);
    }

    public function testVatRecapAndTotalsWithoutRounding(): void
    {
        $viewer = $this->makeViewer(
            $this->baseRecord(),
            recap: [
                ['vat_pct' => '21.00', 'base' => '6000.00', 'tax' => '1260.00', 'total' => '7260.00'],
            ],
        );
        $content = $this->detailContent($viewer);

        $this->assertSame(
            [['vat_pct' => '21', 'rate_note' => null, 'subject' => null, 'base' => '6 000,00', 'tax' => '1 260,00', 'total' => '7 260,00']],
            $content['vat_recap'],
        );
        $this->assertSame([
            'currency' => 'CZK',
            'base'     => '6 000,00',
            'vat'      => '1 260,00',
            'amount'   => '7 260,00',
            'rounding' => null,
            'dom'      => null,
        ], $content['totals']);
    }

    public function testForeignCurrencyAddsExchangeRateAndDomTotals(): void
    {
        $viewer = $this->makeViewer($this->baseRecord([
            'doc_currency'     => 'eur',
            'exchange_rate'    => '24.500000',
            'total_base'       => 100.0,
            'total_vat'        => 21.0,
            'total_amount'     => 121.0,
            'total_rounding'   => -0.5,
            'total_base_dom'   => 2450.0,
            'total_vat_dom'    => 514.5,
            'total_amount_dom' => 2964.5,
        ]));
        $content = $this->detailContent($viewer);

        $this->assertSame('24,500', $content['meta']['exchange_rate']);
        $this->assertSame('-0,50', $content['totals']['rounding']);
        $this->assertSame([
            'currency' => 'CZK',
            'base'     => '2 450,00',
            'vat'      => '514,50',
            'amount'   => '2 964,50',
        ], $content['totals']['dom']);
    }

    // ── Přílohy ─────────────────────────────────────────────────────────────

    public function testNoAttachmentsOmitsAttachmentsBlock(): void
    {
        $viewer = $this->makeViewer($this->baseRecord());
        $detail = $viewer->renderDetail(7);

        $this->assertArrayNotHasKey('attachments', $detail);
        $this->assertArrayNotHasKey('attachments', $detail['tabs'][0]['content']);
    }

    public function testMailGroupsComeFirstThenDocAttachments(): void
    {
        $messages = [
            ['id' => 11, 'message_id' => 'MSG-A', 'received_at' => '2026-06-01 10:00:00', 'raw_source_attachment' => null],
        ];
        $filesByMessage = [
            11 => [
                ['id' => 101, 'name' => 'faktura.pdf', 'file_name' => 'faktura.pdf', 'file_size' => 2048, 'mime_type' => 'application/pdf'],
            ],
        ];
        $docFiles = [
            ['id' => 301, 'name' => 'smlouva.pdf', 'file_name' => 'smlouva.pdf', 'file_size' => 4096, 'mime_type' => 'application/pdf', 'send_with_record' => 1],
            ['id' => 302, 'name' => null, 'file_name' => 'dodatek.pdf', 'file_size' => 10, 'mime_type' => 'application/pdf', 'send_with_record' => 0],
        ];

        $viewer = $this->makeViewer(
            $this->baseRecord(),
            messages: $messages,
            filesByMessage: $filesByMessage,
            docFiles: $docFiles,
        );
        $groups = $this->attachmentGroups($viewer);

        $this->assertCount(2, $groups);

        $this->assertSame('mail', $groups[0]['kind']);
        $this->assertSame('core.mail.incoming', $groups[0]['sourceViewerId']);
        $this->assertSame('MSG-A', $groups[0]['message_id']);
        // Kód mimo vzor MSG-YYYYMMDD-NNNN zůstává v krátkém tvaru beze změny (D8).
        $this->assertSame('MSG-A', $groups[0]['message_code_short']);
        $this->assertSame(11, $groups[0]['message_ndx']);
        $this->assertSame('2026-06-01', $groups[0]['received_at']);
        $this->assertSame(
            ['id' => 101, 'name' => 'faktura.pdf', 'mime_type' => 'application/pdf', 'file_size' => 2048],
            $groups[0]['attachments'][0],
        );

        // Vlastní přílohy dokladu dodává builder (skupina `record`, #136 D21)
        // včetně značky „Odeslat s dokladem“ (#94 D6) jen tam, kde je nastavená.
        $this->assertSame('record', $groups[1]['kind']);
        $this->assertSame(
            ['id' => 301, 'name' => 'smlouva.pdf', 'mime_type' => 'application/pdf', 'file_size' => 4096, 'send_with_record' => true],
            $groups[1]['attachments'][0],
        );
        $this->assertSame(
            ['id' => 302, 'name' => 'dodatek.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10],
            $groups[1]['attachments'][1],
        );
    }

    public function testMailGroupCarriesShortCodeForFullPattern(): void
    {
        // Nadpis skupiny ukazuje krátký tvar, plný kód zůstává pro tooltip
        // (tasks/mail-source-message-link.md D9).
        $messages = [
            ['id' => 11, 'message_id' => 'MSG-20260601-0007', 'received_at' => '2026-06-01 10:00:00', 'raw_source_attachment' => null],
        ];
        $filesByMessage = [
            11 => [
                ['id' => 101, 'name' => 'faktura.pdf', 'file_name' => 'faktura.pdf', 'file_size' => 2048, 'mime_type' => 'application/pdf'],
            ],
        ];

        $viewer = $this->makeViewer($this->baseRecord(), messages: $messages, filesByMessage: $filesByMessage);
        $groups = $this->attachmentGroups($viewer);

        $this->assertSame('MSG-20260601-0007', $groups[0]['message_id']);
        $this->assertSame('260601-0007', $groups[0]['message_code_short']);
    }

    public function testMessageWithoutAttachmentsIsSkipped(): void
    {
        $messages = [
            ['id' => 11, 'message_id' => 'MSG-A', 'received_at' => '2026-06-01 10:00:00', 'raw_source_attachment' => null],
        ];
        $viewer = $this->makeViewer($this->baseRecord(), messages: $messages, filesByMessage: [11 => []]);

        $this->assertSame([], $this->attachmentGroups($viewer));
        $this->assertArrayNotHasKey('attachments', $viewer->renderDetail(7));
    }

    public function testRawEmlIsExcludedFromAttachmentQuery(): void
    {
        $messages = [
            ['id' => 11, 'message_id' => 'MSG-A', 'received_at' => '2026-06-01 10:00:00', 'raw_source_attachment' => 99],
        ];
        $filesByMessage = [
            11 => [
                ['id' => 101, 'name' => 'faktura.pdf', 'file_name' => 'faktura.pdf', 'file_size' => 2048, 'mime_type' => 'application/pdf'],
            ],
        ];

        $attachmentQueries = [];
        $viewer = $this->makeViewer(
            $this->baseRecord(),
            messages: $messages,
            filesByMessage: $filesByMessage,
            attachmentQueries: $attachmentQueries,
        );
        $viewer->renderDetail(7);

        // První dotaz = přílohy zprávy (s vyloučením raw .eml), druhý =
        // vlastní přílohy dokladu od builderu (table_id 401 z definice tabulky).
        $this->assertCount(2, $attachmentQueries);
        $this->assertStringContainsString('AND `id` != %i', $attachmentQueries[0]['sql']);
        $this->assertContains(99, $attachmentQueries[0]['params']);
        $this->assertSame(401, $attachmentQueries[1]['params'][0]);
    }
}
