<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Export;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Accounting\JournalDimensionSet;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Core\Exchange\Document\DocumentValidator;
use Shipard\Module\Core\Exchange\Export\DocumentExporter;
use Shipard\Module\Core\Exchange\Schema\SchemaLoader;
use Shipard\Module\Core\Exchange\Schema\SchemaValidator;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Core\Database\ModuleTables;

class DocumentExporterTest extends TestCase
{
    /** @return array<string, mixed> */
    private function headRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 100, 'doc_type' => 'invni', 'number_series' => 2, 'sequence_number' => 7,
            'doc_number' => 'FP-2026-0007', 'doc_text' => 'Konzultace červen', 'partner_doc_number' => '2026031',
            'partner' => 5, 'partner_address' => 9, 'partner_bank' => 3,
            'partner_bank_account' => '123456789/0100', 'partner_bank_iban' => 'CZ6501000000000123456789', 'partner_bank_bic' => 'KOMBCZPP',
            'issue_date' => new \DateTimeImmutable('2026-06-01'), 'due_date' => '2026-06-15', 'accounting_date' => '2026-06-01',
            'vat_duzp' => '2026-06-01', 'vat_dppd' => null, 'period_from' => null, 'period_to' => null,
            'fiscal_year' => 1, 'fiscal_month' => 6, 'vat_registration' => 1, 'vat_period' => 12,
            'vat_mode' => 1, 'vat_calc_source' => 0, 'vat_place' => 0,
            'vat_rate_source' => 0, 'vat_rate_date' => null,
            'doc_currency' => 'czk', 'home_currency' => 'czk', 'exchange_rate' => null,
            'total_rounding_auto' => 0, 'total_rounding_mode' => 0, 'vat_rounding_mode' => 0,
            'total_base' => '1500.00', 'total_vat' => '315.00', 'total_amount' => '1815.00', 'total_rounding' => '0.00',
            'total_base_dom' => '1500.00', 'total_vat_dom' => '315.00', 'total_amount_dom' => '1815.00', 'total_rounding_dom' => '0.00',
            'payment_method' => 1, 'bank_account' => 4, 'payment_reference' => '2026031', 'specific_symbol' => null, 'constant_symbol' => '0308',
            'source_kind' => 'aiExtraction', 'source_message' => 55, 'source_extracted_at' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'supplier_snapshot' => '{}', 'customer_snapshot' => null,
            'notice' => 'interní', 'doc_notice' => null,
            'corrective' => 0, 'corrected_doc' => null, 'corrected_doc_number' => null, 'corrected_doc_date' => null, 'correction_reason' => null,
            'docState' => 40, 'docStateMain' => 4, 'doc_state_changed_at' => null,
            'accounting_state' => 1, 'accounting_messages' => null,
            // joins
            'doc_number_code' => '1', 'series_code' => 'invni', 'series_cash_desk' => null,
            'vat_reg_code' => 'cz', 'own_bank_code' => 'MAIN', 'corrected_ref_number' => null,
        ], $overrides);
    }

    private function db(array $rows = [], array $recap = [], bool $hasAccounting = true, bool $partner = true): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetch')->willReturnCallback(function (string $sql, mixed ...$args) use ($hasAccounting, $partner): ?Row {
            if (str_contains($sql, 'FROM [economy_codebooks_cost_centers]')) {
                $codes = [3 => 'S01', 5 => 'V01'];
                return isset($codes[(int) ($args[0] ?? 0)]) ? new Row(['code' => $codes[(int) $args[0]]]) : null;
            }
            if (str_contains($sql, 'FROM [economy_work_orders_heads]')) {
                return (int) ($args[0] ?? 0) === 8 ? new Row(['number' => 'S0001']) : null;
            }
            if (str_contains($sql, 'SHOW TABLES')) {
                return $hasAccounting ? new Row(['t' => 'economy_accounting_accounts']) : null;
            }
            if (str_contains($sql, 'FROM [base_persons_persons]')) {
                return $partner ? new Row([
                    'id' => 5, 'full_name' => 'Dodavatel a.s.', 'company_id' => '87654321', 'tax_id' => 'CZ87654321',
                    'vat_id' => 'CZ87654321', 'court_registration' => null, 'email' => 'fakturace@dodavatel.example',
                    'phone' => null, 'web' => 'https://dodavatel.example',
                ]) : null;
            }
            if (str_contains($sql, 'FROM [base_persons_addresses]')) {
                return new Row([
                    'street' => 'Krátká', 'house_number' => '1', 'city' => 'Brno', 'city_part' => null,
                    'zip' => '60200', 'country' => 'CZ', 'registry_code' => null,
                ]);
            }
            return null;
        });
        // Reference strany přirozeným klíčem (`CanonicalParty::withReference`).
        $db->method('fetchSingle')->willReturnCallback(
            static fn (string $sql): ?string => str_contains($sql, '[person_id] FROM [base_persons_persons]') ? 'F00005' : null,
        );
        $db->method('fetchAll')->willReturnCallback(function (string $sql) use ($rows, $recap): array {
            $data = match (true) {
                str_contains($sql, 'FROM [docs_core_rows]')      => $rows,
                str_contains($sql, 'FROM [docs_core_vat_recap]') => $recap,
                default => [],
            };
            return array_map(static fn(array $r) => new Row($r), $data);
        });
        return $db;
    }

    /** @return array<string, mixed> */
    private function itemRowRow(): array
    {
        return [
            'id' => 1, 'doc_head' => 100, 'row_kind' => 1, 'operation' => 'purchase.services', 'order_pos' => 1,
            'item' => 11, 'description' => 'Konzultace IT – červen', 'unit' => 3, 'quantity' => '1.0000',
            'unit_price' => '1500.0000', 'total_price' => '1500.0000', 'price_calc_mode' => 0,
            'discount_pct' => null, 'discount_amount' => null, 'vat_code' => 'highEU', 'vat_pct' => '21.00',
            'vat_base' => '1500.00', 'vat_amount' => '315.00', 'vat_total' => '1815.00',
            'vat_base_dom' => '1500.00', 'vat_amount_dom' => '315.00', 'vat_total_dom' => '1815.00',
            'partner' => null, 'payment_reference' => null, 'specific_symbol' => null, 'constant_symbol' => null,
            'due_date' => null, 'account' => null, 'acc_side' => null,
            'item_code' => 'K-001', 'item_name' => 'Konzultace IT', 'unit_code' => 'hour', 'unit_shortcut' => 'h',
            'account_number' => null, 'partner_person_id' => null,
        ];
    }

    /**
     * Cílové tabulky dimenzí — přirozený klíč říká jejich definice (#166 D8).
     *
     * @return array<string, \Shipard\Core\Database\TableDefinition>
     */
    private static function dimensionTables(): array
    {
        return ModuleTables::load('economy_codebooks_cost_centers', 'economy_assets_assets');
    }

    public function testDimensionWithoutTableDefinitionIsNotCarried(): void
    {
        // #166: konfigurace dimenzí bez definic tabulek — žádná dimenze není
        // přenosná. Export projde; varování jen za dimenzi, kterou doklad nese.
        $rows = [['cost_center' => 5] + $this->itemRowRow()];
        $exporter = new DocumentExporter($this->db(rows: $rows), $this->configWithDimensions());

        $c = $exporter->exportDocument($this->headRow(['cost_center' => 3, 'asset' => null]))->data;

        $this->assertArrayNotHasKey('dimensions', $c);
        $this->assertArrayNotHasKey('dimensions', $c['rows'][0]);
        $warnings = $exporter->getWarnings();
        $this->assertCount(1, $warnings, implode("\n", $warnings));
        $this->assertStringContainsString('dimenze Středisko se do sady nepřenáší (1 dokladů)', $warnings[0]);
        $this->assertStringContainsString(
            'tabulka economy_codebooks_cost_centers není mezi aktivními tabulkami zdroje dat',
            $warnings[0],
        );

        // Doklad, který žádnou dimenzi nenese, varování nedá.
        $silent = new DocumentExporter($this->db(rows: [$this->itemRowRow()]), $this->configWithDimensions());
        $silent->exportDocument($this->headRow());
        $this->assertSame([], $silent->getWarnings());
    }

    public function testDimensionOfInactiveModuleIsNotCarriedAndOthersAre(): void
    {
        // #166: dimenze deklaruje economy.accounting, který na modulech
        // zakázek a majetku nezávisí — zdroj dat bez nich má tři dimenze,
        // ale definici jen pro středisko. Středisko se přenese, zbylé dvě
        // se nepřenesou s varováním.
        $config = $this->configWithDimensions([
            'workOrder' => [
                'id' => 'workOrder', 'rowColumn' => 'work_order', 'headColumn' => 'work_order', 'journalColumn' => 'work_order',
                'table' => 'economy_work_orders_heads', 'name' => 'Zakázka',
            ],
        ]);
        $rows = [['cost_center' => 5, 'work_order' => 8, 'asset' => null] + $this->itemRowRow()];
        $exporter = new DocumentExporter(
            $this->db(rows: $rows),
            $config,
            tables: ModuleTables::load('economy_codebooks_cost_centers'),
        );

        $c = $exporter->exportDocument($this->headRow(['cost_center' => 3, 'work_order' => 8, 'asset' => 7]))->data;

        $this->assertSame(['costCenter' => '@S01'], $c['dimensions']);
        $this->assertSame(['costCenter' => '@V01'], $c['rows'][0]['dimensions']);
        $warnings = $exporter->getWarnings();
        $this->assertCount(2, $warnings, implode("\n", $warnings));
        $all = implode("\n", $warnings);
        $this->assertStringContainsString(
            'dimenze Zakázka se do sady nepřenáší (1 dokladů) — tabulka economy_work_orders_heads není mezi aktivními tabulkami zdroje dat',
            $all,
        );
        $this->assertStringContainsString(
            'dimenze Majetek se do sady nepřenáší (1 dokladů) — tabulka economy_assets_assets není mezi aktivními tabulkami zdroje dat',
            $all,
        );
    }

    /**
     * cfgItem dimenzí deníku jako na DS: středisko (setup sady) a majetek (mimo sadu).
     *
     * @param array<string, array<string, string>> $extra další dimenze
     */
    private function configWithDimensions(array $extra = []): ConfigRuntime
    {
        $dimensions = $extra + [
            'costCenter' => [
                'id' => 'costCenter', 'rowColumn' => 'cost_center', 'headColumn' => 'cost_center',
                'journalColumn' => 'cost_center', 'table' => 'economy_codebooks_cost_centers',
                'name' => 'Středisko',
            ],
            'asset' => [
                'id' => 'asset', 'rowColumn' => 'asset', 'headColumn' => 'asset', 'journalColumn' => 'asset',
                'table' => 'economy_assets_assets', 'name' => 'Majetek',
            ],
        ];
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            static fn (string $id): mixed => $id === JournalDimensionSet::CFG_ITEM ? $dimensions : null,
        );
        return $config;
    }

    public function testDimensionsAreExportedByNaturalKeyOnlyWhenTheDatasetCarriesThem(): void
    {
        // #110 T2: středisko kódem na hlavičce i řádku; majetek sada nenese
        // (karty nejsou její součást) — vynechá se s jedním varováním.
        $rows = [
            ['cost_center' => 5, 'asset' => 7] + $this->itemRowRow(),
            ['id' => 2, 'order_pos' => 2, 'cost_center' => null, 'asset' => null] + $this->itemRowRow(),
        ];
        $exporter = new DocumentExporter($this->db(rows: $rows), $this->configWithDimensions(), tables: self::dimensionTables());

        $c = $exporter->exportDocument($this->headRow(['cost_center' => 3, 'asset' => 7]))->data;

        $this->assertSame(['costCenter' => '@S01'], $c['dimensions']);
        $this->assertSame(['costCenter' => '@V01'], $c['rows'][0]['dimensions']);
        $this->assertArrayNotHasKey('dimensions', $c['rows'][1]);
        $this->assertSame([], (new SchemaValidator(SchemaLoader::default()))->validate($c, 'shpd.docs.document', '1'));

        $exporter->exportDocument($this->headRow(['id' => 101, 'doc_number' => 'FP-2026-0008', 'cost_center' => null, 'asset' => 7]));
        $warnings = array_values(array_filter($exporter->getWarnings(), static fn(string $w): bool => str_contains($w, 'Majetek')));
        $this->assertCount(1, $warnings, 'jedno varování per dimenze, ne per doklad');
        $this->assertStringContainsString('2 dokladů', $warnings[0]);
    }

    public function testWorkOrderDimensionIsPortableOnlyWithItsSection(): void
    {
        // #131 fáze 2b (D31): zakázky nejsou v setup/, ale ve vlastní sekci
        // workOrders/ — dump ji ohlásí jako přenosnou tabulku jen tehdy.
        $dimensions = [
            'workOrder' => [
                'id' => 'workOrder', 'rowColumn' => 'work_order', 'headColumn' => 'work_order', 'journalColumn' => 'work_order',
                'table' => 'economy_work_orders_heads', 'name' => 'Zakázka',
            ],
        ];
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            static fn (string $id): mixed => $id === JournalDimensionSet::CFG_ITEM ? $dimensions : null,
        );
        $rows = [['work_order' => 8] + $this->itemRowRow()];

        $tables = ModuleTables::load('economy_work_orders_heads');
        $without = new DocumentExporter($this->db(rows: $rows), $config, tables: $tables);
        $c = $without->exportDocument($this->headRow(['work_order' => 8]))->data;
        $this->assertArrayNotHasKey('dimensions', $c);
        $this->assertArrayNotHasKey('dimensions', $c['rows'][0]);
        $this->assertCount(1, array_filter($without->getWarnings(), static fn(string $w): bool => str_contains($w, 'Zakázka')));

        $with = new DocumentExporter($this->db(rows: $rows), $config, ['economy_work_orders_heads'], $tables);
        $c = $with->exportDocument($this->headRow(['work_order' => 8]))->data;
        $this->assertSame(['workOrder' => '@S0001'], $c['dimensions'], 'hlavička číslem zakázky');
        $this->assertSame(['workOrder' => '@S0001'], $c['rows'][0]['dimensions'], 'řádek číslem zakázky');
        $this->assertSame([], $with->getWarnings());
    }

    public function testAssetDimensionIsPortableWithItsSectionAndPostingDocumentsAreSkipped(): void
    {
        // #131 fáze 2c (D38, D40): karty v sekci assets/ dělají dimenzi majetku
        // přenosnou (inventární číslo na řádku pořízení); doklad zaúčtování
        // majetku (řádky asset.*) se nepřenáší — po seedu ho založí Odpisy za období.
        $rows = [['asset' => 7, 'operation' => 'purchase.asset', 'account' => 42, 'account_number' => '042100', 'item' => null, 'item_code' => null, 'item_name' => null] + $this->itemRowRow()];
        $db = $this->createMock(Connection::class);
        $db->method('fetch')->willReturnCallback(static function (string $sql, mixed ...$args): ?Row {
            if (str_contains($sql, 'FROM [economy_assets_assets]')) {
                return (int) ($args[0] ?? 0) === 7 ? new Row(['asset_number' => 'MA0001']) : null;
            }
            if (str_contains($sql, 'SHOW TABLES')) {
                return new Row(['t' => 'economy_accounting_accounts']);
            }
            return null;
        });
        $db->method('fetchAll')->willReturnCallback(function (string $sql, mixed ...$args) use ($rows): array {
            if (str_contains($sql, 'SELECT DISTINCT [doc_head] FROM [docs_core_rows] WHERE [operation] LIKE %like~')) {
                $this->assertSame('asset.', $args[0]);
                return [new Row(['doc_head' => 200])];
            }
            if (str_contains($sql, 'FROM [docs_core_heads] AS [h]')) {
                return [
                    new Row($this->headRow(['partner' => null, 'asset' => null])),
                    new Row($this->headRow(['id' => 200, 'doc_type' => 'cmnbkp', 'doc_number' => 'MA260001', 'partner' => null, 'asset' => null])),
                ];
            }
            if (str_contains($sql, 'FROM [docs_core_rows]')) {
                return array_map(static fn(array $r) => new Row($r), $rows);
            }
            return [];
        });

        $exporter = new DocumentExporter($db, $this->configWithDimensions(), ['economy_assets_assets'], self::dimensionTables());
        $records = $exporter->exportByIds([100, 200]);

        $this->assertSame([100], array_map(static fn($r) => $r->id, $records), 'doklad zaúčtování majetku vynechán');
        $row = $records[0]->data['rows'][0];
        $this->assertSame('purchase.asset', $row['operation']);
        $this->assertSame('@042100', $row['account'], 'řádek pořízení nese účet přímo');
        $this->assertSame(['asset' => '@MA0001'], $row['dimensions'], 'karta inventárním číslem');
        $this->assertArrayNotHasKey('dimensions', $records[0]->data, 'hlavička bez karty');
        $warnings = $exporter->getWarnings();
        $this->assertCount(1, $warnings, implode("\n", $warnings));
        $this->assertStringContainsString('docs MA260001: doklad zaúčtování majetku (řádky asset.*) se nepřenáší', $warnings[0]);
    }

    public function testWithoutConfigNoDimensionsAreExported(): void
    {
        $c = (new DocumentExporter($this->db(rows: [['cost_center' => 5] + $this->itemRowRow()])))
            ->exportDocument($this->headRow(['cost_center' => 3]))->data;

        $this->assertArrayNotHasKey('dimensions', $c);
        $this->assertArrayNotHasKey('dimensions', $c['rows'][0]);
    }

    public function testReceivedInvoiceMapsToCanonicalAndValidates(): void
    {
        $db = $this->db(
            rows: [$this->itemRowRow()],
            recap: [['id' => 1, 'doc_head' => 100, 'vat_code' => 'highEU', 'vat_pct' => '21.00', 'base' => '1500.00',
                     'tax' => '315.00', 'total' => '1815.00', 'is_reverse_pair' => 0, 'order_pos' => 0]],
        );
        $exporter = new DocumentExporter($db);
        $record = $exporter->exportDocument($this->headRow());
        $c = $record->data;

        $this->assertSame(100, $record->id);
        $this->assertSame('FP-2026-0007', $record->slug);
        $this->assertSame('invoiceReceived', $c['docType']);
        $this->assertSame('2026031', $c['docNumber'], 'canonical docNumber is the partner\'s number');
        $this->assertSame('Konzultace červen', $c['docText']);
        $this->assertSame('customer', $c['selfParty']);
        $this->assertArrayNotHasKey('customer', $c);
        // Okamžik s posunem zóny zdroje dat (#179 D6) — testy běží v UTC.
        $this->assertSame(['kind' => 'aiExtraction', 'extractedAt' => '2026-06-01T08:00:00+00:00'], $c['source']);

        $supplier = $c['supplier'];
        $this->assertSame('@F00005', $supplier['ref'], 'strana = objekt s referencí přirozeným klíčem a daty (#166 D34)');
        $this->assertSame('ref', array_key_first($supplier));
        $this->assertSame('Dodavatel a.s.', $supplier['name']);
        $this->assertSame('cz', $supplier['country']);
        $this->assertSame('87654321', $supplier['companyId']);
        $this->assertSame(['street' => 'Krátká', 'houseNumber' => '1', 'city' => 'Brno', 'zip' => '60200', 'country' => 'cz'], $supplier['address']);
        $this->assertSame(['email' => 'fakturace@dodavatel.example', 'web' => 'https://dodavatel.example'], $supplier['contact']);
        $this->assertSame(
            ['accountNumber' => '123456789/0100', 'iban' => 'CZ6501000000000123456789', 'bic' => 'KOMBCZPP'],
            $supplier['bankAccount'],
        );

        $this->assertSame(
            ['issueDate' => '2026-06-01', 'dueDate' => '2026-06-15', 'accountingDate' => '2026-06-01', 'taxPointDate' => '2026-06-01'],
            $c['dates'],
        );
        $this->assertSame('CZK', $c['currency']);
        $this->assertSame(
            [
                'mode' => 'fromBase', 'place' => 'domestic', 'registration' => '@cz',
                'recapSource' => 'computed', 'calcSource' => 'header', 'controlStatementMode' => 'auto',
            ],
            $c['vat'],
            'autorita rekapitulace i metoda výpočtu musí přežít round-trip',
        );
        $this->assertSame(['method' => 'bankTransfer', 'ownBankAccount' => '@MAIN', 'paymentReference' => '2026031', 'constantSymbol' => '0308'], $c['payment']);
        $this->assertSame('@invni', $c['numberSeries']);
        $this->assertSame(['internal' => 'interní'], $c['notes']);

        $row = $c['rows'][0];
        $this->assertSame('item', $row['rowKind']);
        $this->assertSame('purchase.services', $row['operation']);
        $this->assertSame(1, $row['orderPos']);
        $this->assertSame(['ref' => '@K-001', 'name' => 'Konzultace IT'], $row['item']);
        $this->assertSame('hour', $row['unit']);
        $this->assertSame(1.0, $row['quantity']);
        $this->assertSame(1500.0, $row['unitPrice']);
        $this->assertSame('fromUnitPrice', $row['priceCalcMode']);
        $this->assertSame(['code' => 'highEU', 'pct' => 21.0], $row['vat']);
        $this->assertSame(['vatBase' => 1500.0, 'vatAmount' => 315.0, 'vatTotal' => 1815.0], $row['computed']);
        $this->assertSame('Konzultace IT – červen', $row['description']);
        $this->assertArrayNotHasKey('account', $row);

        $this->assertSame([['vatCode' => 'highEU', 'vatPct' => 21.0, 'base' => 1500.0, 'tax' => 315.0, 'total' => 1815.0]], $c['vatRecap']);
        $this->assertSame(
            ['totalBase' => 1500.0, 'totalVat' => 315.0, 'totalAmount' => 1815.0, 'totalRounding' => 0.0, 'totalRoundingAuto' => false],
            $c['totals'],
            '0.0 and false are values, not empty — kept',
        );

        $this->assertSame([
            'targetDocState' => 40,
            'importNumber'   => ['docNumber' => 'FP-2026-0007', 'sequenceNumber' => 7],
        ], $c['applyOptions']);

        $this->assertSame([], $exporter->getWarnings());

        $schema = (new SchemaValidator(SchemaLoader::default()))->validate($c, 'shpd.docs.document', '1');
        $this->assertSame([], $schema, 'exported canonical must validate against the docs schema');
        $errors = array_filter((new DocumentValidator())->validate($c), static fn(array $i): bool => $i['severity'] === 'error');
        $this->assertSame([], array_values($errors), 'exported canonical must pass DocumentValidator');
    }

    /** Ruční zařazení do KH musí přežít dump → seed (#77). */
    public function testSourceRefIsExportedOnlyWhenFilled(): void
    {
        // #166 D46, U6: sady nesou původ včetně identifikátoru ve zdroji.
        $exporter = new DocumentExporter($this->db());

        $source = $exporter->exportDocument($this->headRow(['source_kind' => 'api', 'source_ref' => 'ORD-42']))->data['source'];
        $this->assertSame('api', $source['kind']);
        $this->assertSame('ORD-42', $source['ref']);
        $this->assertArrayNotHasKey('ref', $exporter->exportDocument($this->headRow())->data['source'], 'bez identifikátoru: null se ořeže');
    }

    public function testFiscalPeriodTypeRoundTrips(): void
    {
        // #69 D20: uzávěrkový doklad musí přežít dump → seed, jinak by ho
        // cílový DS zařadil do běžného měsíce a saldo vzalo jako úhradu.
        $exporter = new DocumentExporter($this->db());

        $this->assertSame('closing', $exporter->exportDocument($this->headRow(['fiscal_period_type' => 'closing']))->data['fiscalPeriodType']);
        $this->assertArrayNotHasKey('fiscalPeriodType', $exporter->exportDocument($this->headRow())->data, 'běžný doklad: null se ořeže');
    }

    /**
     * Opravný daňový doklad (#92 D10, task B U5): blok `correction` jen
     * u dokladu s příznakem — číslo, datum plnění a důvod ze sloupců; odkaz
     * referencí číslem původního dokladu, jen když existuje (#166 D30).
     */
    public function testCorrectionBlockExportedOnlyForCorrectiveDocument(): void
    {
        $exporter = new DocumentExporter($this->db());

        $this->assertArrayNotHasKey('correction', $exporter->exportDocument($this->headRow())->data, 'běžný doklad blok nenese');

        $c = $exporter->exportDocument($this->headRow([
            'doc_type' => 'invno', 'corrective' => 1, 'corrected_doc' => 77,
            'corrected_doc_number' => 'FV26-00123', 'corrected_doc_date' => new \DateTimeImmutable('2026-03-15'),
            'correction_reason' => 'Sleva za vadu', 'corrected_ref_number' => 'FV26-00123',
        ]))->data;
        $this->assertSame(
            ['originalDoc' => '@FV26-00123', 'originalDocNumber' => 'FV26-00123', 'originalTaxPointDate' => '2026-03-15', 'reason' => 'Sleva za vadu'],
            $c['correction'],
        );

        // Bez odkazu (souhrnný opravný doklad) zůstává jen číslo jako text.
        $text = $exporter->exportDocument($this->headRow([
            'doc_type' => 'invno', 'corrective' => 1, 'corrected_doc' => null,
            'corrected_doc_number' => 'FV26-00123 až 00130', 'correction_reason' => 'Bonus',
        ]))->data;
        $this->assertSame(['originalDocNumber' => 'FV26-00123 až 00130', 'reason' => 'Bonus'], $text['correction']);
        $this->assertSame('invoiceIssued', $c['docType']);

        $schema = new SchemaValidator(SchemaLoader::default());
        $this->assertSame([], $schema->validate($c, 'shpd.docs.document', '1'), 'blok odpovídá schématu');
    }

    /** Import ze starého Shipardu nese jen příznak — blok se samými null nesmí prune odstranit (U1). */
    public function testCorrectionBlockWithOnlyFlagSurvivesPrune(): void
    {
        $exporter = new DocumentExporter($this->db());

        $c = $exporter->exportDocument($this->headRow(['doc_type' => 'invno', 'corrective' => 1]))->data;
        $this->assertSame(['originalDocNumber' => null, 'originalTaxPointDate' => null, 'reason' => null], $c['correction']);

        $schema = new SchemaValidator(SchemaLoader::default());
        $this->assertSame([], $schema->validate($c, 'shpd.docs.document', '1'));
    }

    /** #73 D8: automatika musí přežít dump → seed — deklarovaná částka by ji bez příznaku vypnula. */
    public function testTotalRoundingAutoRoundTrips(): void
    {
        $exporter = new DocumentExporter($this->db());

        $this->assertTrue($exporter->exportDocument($this->headRow(['total_rounding_auto' => 1]))->data['totals']['totalRoundingAuto']);
        $this->assertFalse($exporter->exportDocument($this->headRow())->data['totals']['totalRoundingAuto']);

        $row = $this->headRow();
        unset($row['total_rounding_auto']);
        $this->assertArrayNotHasKey(
            'totalRoundingAuto',
            $exporter->exportDocument($row)->data['totals'],
            'zdroj dat před ds-upgrade: bez sloupce se klíč ořeže',
        );
    }

    /**
     * #166 D25, U5: mód zaokrouhlení jen s nevýchozí hodnotou — dump dokladů,
     * kterých se to netýká, se nezmění. Mód celkové částky jen při vypnuté
     * automatice (jinak ho určuje způsob úhrady).
     */
    public function testRoundingModesAreExportedOnlyWhenNotDefault(): void
    {
        $exporter = new DocumentExporter($this->db());
        $schema = new SchemaValidator(SchemaLoader::default());

        $default = $exporter->exportDocument($this->headRow(['total_rounding_mode' => 0, 'vat_rounding_mode' => 0]))->data;
        $this->assertArrayNotHasKey('totalRoundingMode', $default['totals']);
        $this->assertArrayNotHasKey('roundingMode', $default['vat']);

        $manual = $exporter->exportDocument($this->headRow(['total_rounding_mode' => 3, 'vat_rounding_mode' => 1]))->data;
        $this->assertSame('unitUp', $manual['totals']['totalRoundingMode']);
        $this->assertFalse($manual['totals']['totalRoundingAuto']);
        $this->assertSame('unit', $manual['vat']['roundingMode']);
        $this->assertSame([], $schema->validate($manual, 'shpd.docs.document', '1'));

        foreach ([1 => 'unit', 4 => 'unitDown', 5 => 'fiveCent'] as $code => $name) {
            $this->assertSame(
                $name,
                $exporter->exportDocument($this->headRow(['total_rounding_mode' => $code]))->data['totals']['totalRoundingMode'],
            );
        }

        $auto = $exporter->exportDocument($this->headRow(['total_rounding_auto' => 1, 'total_rounding_mode' => 1]))->data;
        $this->assertArrayNotHasKey('totalRoundingMode', $auto['totals'], 'při automatice mód určuje způsob úhrady');

        $legacy = $exporter->exportDocument($this->headRow(['total_rounding_mode' => 2]))->data;
        $this->assertArrayNotHasKey('totalRoundingMode', $legacy['totals'], 'historický kód 2 se chová jako na haléře');
    }

    public function testManualControlStatementModeIsExported(): void
    {
        $exporter = new DocumentExporter($this->db(rows: [$this->itemRowRow()]));

        $record = $exporter->exportDocument($this->headRow(['cs_mode' => 3]));
        $this->assertSame('exclude', $record->data['vat']['controlStatementMode']);

        $record = $exporter->exportDocument($this->headRow(['cs_mode' => 1]));
        $this->assertSame('detail', $record->data['vat']['controlStatementMode']);
    }

    public function testIssuedInvoicePutsPartnerOnCustomerSide(): void
    {
        $c = (new DocumentExporter($this->db()))->exportDocument($this->headRow([
            'doc_type' => 'invno', 'doc_number' => 'FV-2026-0001', 'sequence_number' => 1,
        ]))->data;

        $this->assertSame('invoiceIssued', $c['docType']);
        $this->assertSame('supplier', $c['selfParty']);
        $this->assertArrayNotHasKey('supplier', $c);
        $this->assertSame('Dodavatel a.s.', $c['customer']['name']);
        $this->assertArrayNotHasKey('bankAccount', $c['customer'], 'partner bank columns describe the supplier only');
    }

    /** Zálohová faktura vydaná (#79 D1): kanonický typ proformaIssued, partner = odběratel. */
    public function testIssuedProformaMapsToProformaIssuedOnCustomerSide(): void
    {
        $c = (new DocumentExporter($this->db()))->exportDocument($this->headRow([
            'doc_type' => 'invpo', 'doc_number' => '122600001', 'sequence_number' => 1,
        ]))->data;

        $this->assertSame('proformaIssued', $c['docType']);
        $this->assertSame('supplier', $c['selfParty']);
        $this->assertArrayNotHasKey('supplier', $c);
        $this->assertSame('Dodavatel a.s.', $c['customer']['name']);
    }

    /** Zálohová faktura přijatá (#106 D1): kanonický typ proformaReceived, partner = dodavatel vč. bankovního spojení. */
    public function testReceivedProformaMapsToProformaReceivedOnSupplierSide(): void
    {
        $c = (new DocumentExporter($this->db()))->exportDocument($this->headRow([
            'doc_type' => 'invpi', 'doc_number' => '222600001', 'sequence_number' => 1,
        ]))->data;

        $this->assertSame('proformaReceived', $c['docType']);
        $this->assertSame('customer', $c['selfParty']);
        $this->assertArrayNotHasKey('customer', $c);
        $this->assertSame('Dodavatel a.s.', $c['supplier']['name']);
        $this->assertSame('123456789/0100', $c['supplier']['bankAccount']['accountNumber'], 'kam platit — spojení dodavatele jako u FPB');
    }

    public function testDraftWithoutNumberHasNoImportNumberAndDraftSlug(): void
    {
        $c = (new DocumentExporter($this->db(partner: false)))->exportDocument($this->headRow([
            'doc_number' => null, 'sequence_number' => null, 'partner' => null, 'docState' => 10, 'own_bank_code' => null, 'bank_account' => null,
        ]));

        $this->assertSame('koncept invni', $c->slug);
        $this->assertSame(['targetDocState' => 10], $c->data['applyOptions']);
        $this->assertSame('@invni', $c->data['numberSeries']);
        $this->assertArrayNotHasKey('supplier', $c->data);
    }

    public function testNullSequenceNumberIsPreservedAsExplicitNull(): void
    {
        $c = (new DocumentExporter($this->db()))->exportDocument($this->headRow([
            'doc_number' => 'FP-2026-0007-2', 'sequence_number' => null,
        ]))->data;

        $this->assertSame(['docNumber' => 'FP-2026-0007-2', 'sequenceNumber' => null], $c['applyOptions']['importNumber']);
    }

    public function testStateEightyWithoutNumberFallsBackToDraft(): void
    {
        $c = (new DocumentExporter($this->db()))->exportDocument($this->headRow([
            'doc_number' => null, 'sequence_number' => null, 'docState' => 80,
        ]))->data;

        $this->assertSame(10, $c['applyOptions']['targetDocState']);
    }

    public function testAccountingDocumentRowsCarryAccountAndSide(): void
    {
        $row = $this->itemRowRow();
        $row['operation'] = 'acc.record';
        $row['item'] = null;
        $row['item_code'] = null;
        $row['item_name'] = null;
        $row['account'] = 9;
        $row['account_number'] = '518100';
        $row['acc_side'] = 1;
        $row['price_calc_mode'] = 1;
        $row['partner'] = 5;
        $row['partner_person_id'] = 'F00005';

        $exporter = new DocumentExporter($this->db(rows: [$row], partner: false));
        $c = $exporter->exportDocument($this->headRow([
            'doc_type' => 'cmnbkp', 'doc_number' => 'UD-2026-0003', 'sequence_number' => 3, 'partner' => null,
        ]))->data;

        $this->assertSame('accountingDocument', $c['docType']);
        $this->assertArrayNotHasKey('selfParty', $c);
        $this->assertArrayNotHasKey('partner', $c, 'doklad bez partnera hlavičky pole nenese');
        $this->assertSame('@518100', $c['rows'][0]['account']);
        $this->assertSame('credit', $c['rows'][0]['accSide']);
        $this->assertSame('fromTotal', $c['rows'][0]['priceCalcMode']);
        $this->assertArrayNotHasKey('item', $c['rows'][0]);
        // Partner řádku jde polem (#166 D30) — reference číslem osoby, bez varování.
        $this->assertSame('@F00005', $c['rows'][0]['partner']);
        $this->assertSame([], $exporter->getWarnings());
    }

    /** #166 D30: partner hlavičky účetního dokladu jde polem `partner` (objekt s `ref` a daty), ne stranou. */
    public function testAccountingDocumentHeadPartnerIsExportedAsPartnerField(): void
    {
        $exporter = new DocumentExporter($this->db());
        $c = $exporter->exportDocument($this->headRow([
            'doc_type' => 'cmnbkp', 'doc_number' => 'UD-2026-0004', 'sequence_number' => 4, 'partner' => 5,
        ]))->data;

        $this->assertSame('@F00005', $c['partner']['ref']);
        $this->assertSame('Dodavatel a.s.', $c['partner']['name']);
        $this->assertArrayNotHasKey('bankAccount', $c['partner'], 'bankovní spojení nese jen strana dodavatele');
        $this->assertArrayNotHasKey('supplier', $c);
        $this->assertArrayNotHasKey('customer', $c);
        $this->assertSame([], $exporter->getWarnings());
        $this->assertSame($this->keyIndex($c, 'dates') - 1, $this->keyIndex($c, 'partner'), 'partner hned před dates');
    }

    /** Partner řádku bez čísla osoby nejde odkázat — varování a pole se vynechá; faktura pole `partner` nenese. */
    public function testRowPartnerWithoutPersonNumberIsSkippedWithWarning(): void
    {
        $row = $this->itemRowRow();
        $row['partner'] = 7;

        $exporter = new DocumentExporter($this->db(rows: [$row]));
        $c = $exporter->exportDocument($this->headRow())->data;

        $this->assertArrayNotHasKey('partner', $c['rows'][0]);
        $this->assertArrayNotHasKey('partner', $c, 'u faktury je partnerem strana');
        $this->assertCount(1, $exporter->getWarnings());
        $this->assertStringContainsString('partner #7 nemá číslo osoby', $exporter->getWarnings()[0]);
    }

    // ── pokladna na dokladu (#59 D12, #131 krok 0a) ─────────────────────────

    /** Pozice klíče v canonicalu — pořadí musí odpovídat schématu (cashDesk, cashDirection hned za selfParty). */
    private function keyIndex(array $canonical, string $key): int
    {
        $index = array_search($key, array_keys($canonical), true);
        $this->assertNotFalse($index, "klíč {$key} v canonicalu chybí");
        return (int) $index;
    }

    /** Prodejka: pokladna referencí, bez směru, my dodavatel; řadu vázaného typu určuje pokladna — nevyváží se. */
    public function testCashRegisterDocumentCarriesCashDeskWithoutDirection(): void
    {
        $exporter = new DocumentExporter($this->db(rows: [$this->itemRowRow()]));
        $c = $exporter->exportDocument($this->headRow([
            'doc_type' => 'cashreg', 'doc_number' => '14POK2600001', 'sequence_number' => 1, 'doc_number_code' => 'POK',
            'series_code' => 'cashreg-POK', 'series_cash_desk' => 2,
            'cash_desk' => 2, 'cash_dir' => 0, 'cash_desk_code' => 'POK', 'payment_method' => 0,
            'bank_account' => null, 'own_bank_code' => null,
        ]))->data;

        $this->assertSame('cashRegisterDocument', $c['docType']);
        $this->assertSame('@POK', $c['cashDesk']);
        $this->assertArrayNotHasKey('cashDirection', $c, 'prodejka má směr pevně — klíč nenese');
        $this->assertSame('supplier', $c['selfParty']);
        $this->assertArrayNotHasKey('supplier', $c);
        $this->assertSame('Dodavatel a.s.', $c['customer']['name']);
        $this->assertSame('cash', $c['payment']['method']);
        $this->assertSame($this->keyIndex($c, 'selfParty') + 1, $this->keyIndex($c, 'cashDesk'), 'cashDesk hned za selfParty');
        $this->assertSame([
            'targetDocState' => 40,
            'importNumber'   => ['docNumber' => '14POK2600001', 'sequenceNumber' => 1],
        ], $c['applyOptions']);
        $this->assertArrayNotHasKey('numberSeries', $c, 'řadu určuje pokladna');
        $this->assertSame([], $exporter->getWarnings());

        $this->assertSame([], (new SchemaValidator(SchemaLoader::default()))->validate($c, 'shpd.docs.document', '1'));
        $errors = array_filter((new DocumentValidator())->validate($c), static fn(array $i): bool => $i['severity'] === 'error');
        $this->assertSame([], array_values($errors), 'prodejka s pokladnou musí projít DocumentValidator');
    }

    // ── Druh dokladu (#197 D7, U6) ──────────────────────────────────────────

    /** Druh jde kódem; doklad bez druhu ho nese výslovně jako `null`. */
    public function testKindIsWrittenForEveryDocument(): void
    {
        $exporter = new DocumentExporter($this->db(rows: [$this->itemRowRow()]));

        $withKind = $exporter->exportDocument($this->headRow(['doc_kind' => 11, 'doc_kind_code' => 'clenske']))->data;
        $this->assertSame('@clenske', $withKind['kind']);

        $without = $exporter->exportDocument($this->headRow())->data;
        $this->assertArrayHasKey('kind', $without, 'bez klíče by seed vzal druh z řady');
        $this->assertNull($without['kind']);
        $this->assertSame($this->keyIndex($withKind, 'kind'), $this->keyIndex($without, 'kind'), 'klíč drží místo v hlavičce');
        $this->assertSame([], $exporter->getWarnings());

        $this->assertSame([], (new SchemaValidator(SchemaLoader::default()))->validate($withKind, 'shpd.docs.document', '1'));
        $this->assertSame([], (new SchemaValidator(SchemaLoader::default()))->validate($without, 'shpd.docs.document', '1'));
    }

    /** Osiřelý odkaz na druh: varování a doklad bez druhu. */
    public function testKindMissingInCodebookIsWarnedAndDropped(): void
    {
        $exporter = new DocumentExporter($this->db(rows: [$this->itemRowRow()]));
        $c = $exporter->exportDocument($this->headRow(['doc_kind' => 99, 'doc_kind_code' => null]))->data;

        $this->assertNull($c['kind']);
        $this->assertCount(1, $exporter->getWarnings());
        $this->assertStringContainsString('druh dokladu #99', $exporter->getWarnings()[0]);
    }

    /** Výdajový pokladní doklad: směr 2, my odběratel, partner dodavatel vč. bankovního spojení (jako FPB). */
    public function testOutgoingCashDocumentPutsPartnerOnSupplierSide(): void
    {
        $exporter = new DocumentExporter($this->db(rows: [$this->itemRowRow()]));
        $c = $exporter->exportDocument($this->headRow([
            'doc_type' => 'cash', 'doc_number' => '31POK2600002', 'sequence_number' => 2, 'doc_number_code' => 'POK',
            'series_code' => 'cash-POK', 'series_cash_desk' => 2,
            'cash_desk' => 2, 'cash_dir' => 2, 'cash_desk_code' => 'POK', 'payment_method' => 0,
            'bank_account' => null, 'own_bank_code' => null,
        ]))->data;

        $this->assertSame('cashDocument', $c['docType']);
        $this->assertSame('@POK', $c['cashDesk']);
        $this->assertSame(2, $c['cashDirection']);
        $this->assertSame('customer', $c['selfParty']);
        $this->assertArrayNotHasKey('customer', $c);
        $this->assertSame('Dodavatel a.s.', $c['supplier']['name']);
        $this->assertSame('123456789/0100', $c['supplier']['bankAccount']['accountNumber']);
        $this->assertSame($this->keyIndex($c, 'selfParty') + 1, $this->keyIndex($c, 'cashDesk'));
        $this->assertSame($this->keyIndex($c, 'cashDesk') + 1, $this->keyIndex($c, 'cashDirection'), 'cashDirection hned za cashDesk');
        $this->assertSame([], $exporter->getWarnings());

        $this->assertSame([], (new SchemaValidator(SchemaLoader::default()))->validate($c, 'shpd.docs.document', '1'));
        $errors = array_filter((new DocumentValidator())->validate($c), static fn(array $i): bool => $i['severity'] === 'error');
        $this->assertSame([], array_values($errors));
    }

    /** Příjmový pokladní doklad: směr 1, my dodavatel, partner odběratel bez bankovního spojení. */
    public function testIncomingCashDocumentPutsPartnerOnCustomerSide(): void
    {
        $c = (new DocumentExporter($this->db()))->exportDocument($this->headRow([
            'doc_type' => 'cash', 'doc_number' => '31POK2600001', 'sequence_number' => 1, 'doc_number_code' => 'POK',
            'series_code' => 'cash-POK', 'series_cash_desk' => 2,
            'cash_desk' => 2, 'cash_dir' => 1, 'cash_desk_code' => 'POK', 'payment_method' => 0,
        ]))->data;

        $this->assertSame('cashDocument', $c['docType']);
        $this->assertSame(1, $c['cashDirection']);
        $this->assertSame('supplier', $c['selfParty']);
        $this->assertArrayNotHasKey('supplier', $c);
        $this->assertSame('Dodavatel a.s.', $c['customer']['name']);
        $this->assertArrayNotHasKey('bankAccount', $c['customer']);
    }

    /** Vydaná faktura placená hotově: pokladna se přenáší, směr ne (faktura ho nemá). */
    public function testCashPaidInvoiceCarriesCashDeskButNoDirection(): void
    {
        $c = (new DocumentExporter($this->db()))->exportDocument($this->headRow([
            'doc_type' => 'invno', 'doc_number' => 'FV-2026-0002', 'sequence_number' => 2,
            'payment_method' => 0, 'cash_desk' => 2, 'cash_dir' => 0, 'cash_desk_code' => 'POK',
        ]))->data;

        $this->assertSame('invoiceIssued', $c['docType']);
        $this->assertSame('@POK', $c['cashDesk']);
        $this->assertArrayNotHasKey('cashDirection', $c);
        $this->assertSame('cash', $c['payment']['method']);
        $this->assertSame($this->keyIndex($c, 'selfParty') + 1, $this->keyIndex($c, 'cashDesk'));
        $this->assertSame([], (new SchemaValidator(SchemaLoader::default()))->validate($c, 'shpd.docs.document', '1'));
    }

    public function testDocumentWithoutCashDeskHasNeitherCashKey(): void
    {
        $exporter = new DocumentExporter($this->db());
        $c = $exporter->exportDocument($this->headRow(['cash_desk' => null, 'cash_dir' => 0, 'cash_desk_code' => null]))->data;

        $this->assertArrayNotHasKey('cashDesk', $c);
        $this->assertArrayNotHasKey('cashDirection', $c);
        $this->assertSame([], $exporter->getWarnings());
    }

    /** Osiřelá vazba na pokladnu (řádek číselníku chybí) — jako u vlastního bankovního účtu bez kódu. */
    public function testCashDeskWithoutCodeProducesWarning(): void
    {
        $exporter = new DocumentExporter($this->db());
        $c = $exporter->exportDocument($this->headRow(['payment_method' => 0, 'cash_desk' => 7, 'cash_desk_code' => null]))->data;

        $this->assertArrayNotHasKey('cashDesk', $c);
        $this->assertCount(1, $exporter->getWarnings());
        $this->assertStringContainsString('pokladna #7 není v číselníku', $exporter->getWarnings()[0]);
    }

    public function testOwnBankWithoutCodeProducesWarning(): void
    {
        $exporter = new DocumentExporter($this->db());
        $c = $exporter->exportDocument($this->headRow(['own_bank_code' => null]))->data;

        $this->assertArrayNotHasKey('ownBankAccount', $c['payment']);
        $this->assertCount(1, $exporter->getWarnings());
        $this->assertStringContainsString('nemá kód', $exporter->getWarnings()[0]);
    }

    // ── Výslovné null u polí s výchozí hodnotou (#166 D50, U6) ──────────────

    /** @return ConfigRuntime skutečné typy dokladů a pohyby — z nich plynou podmínky výchozích hodnot */
    private function defaultsConfig(): ConfigRuntime
    {
        $modules = dirname(__DIR__, 6) . '/modules';
        return ConfigRuntimeFactory::fromItems([
            'docs.core.docTypes'      => JsoncParser::parseFile($modules . '/docs/core/config/docTypes.jsonc'),
            'docs.core.rowOperations' => JsoncParser::parseFile($modules . '/docs/core/config/rowOperations.jsonc'),
        ]);
    }

    /**
     * Doklad uložený bez vlastního účtu a bez registrace DPH: pokyn by oba
     * při načtení doplnil výchozí hodnotou — export je proto píše `null`.
     */
    public function testEmptyOwnBankAccountAndRegistrationAreExportedAsExplicitNull(): void
    {
        $exporter = new DocumentExporter($this->db(), $this->defaultsConfig());
        $c = $exporter->exportDocument($this->headRow([
            'bank_account' => null, 'own_bank_code' => null, 'vat_registration' => null, 'vat_reg_code' => null,
        ]))->data;

        $this->assertArrayHasKey('ownBankAccount', $c['payment']);
        $this->assertNull($c['payment']['ownBankAccount']);
        $this->assertArrayHasKey('registration', $c['vat']);
        $this->assertNull($c['vat']['registration']);
        $this->assertSame([], $exporter->getWarnings());
    }

    /** Kde výchozí hodnota neplatí, `null` nevzniká: doklad Bez DPH, typ bez vlastního účtu. */
    public function testNoExplicitNullWhereNoDefaultApplies(): void
    {
        $exporter = new DocumentExporter($this->db(), $this->defaultsConfig());

        $noVat = $exporter->exportDocument($this->headRow(['vat_mode' => 0, 'vat_registration' => null, 'vat_reg_code' => null]))->data;
        $this->assertArrayNotHasKey('registration', $noVat['vat']);

        $accounting = $exporter->exportDocument($this->headRow([
            'doc_type' => 'cmnbkp', 'vat_mode' => 0, 'partner' => null,
            'bank_account' => null, 'own_bank_code' => null, 'vat_registration' => null, 'vat_reg_code' => null,
        ]))->data;
        $this->assertArrayNotHasKey('ownBankAccount', $accounting['payment']);
    }

    /** Řádek konceptu bez kódu DPH, jednotky a pohybu: `null`, ne chybějící klíč. */
    public function testEmptyRowColumnsWithDefaultsAreExportedAsExplicitNull(): void
    {
        $row = array_merge($this->itemRowRow(), [
            'operation' => null, 'unit' => null, 'unit_code' => null, 'unit_price' => null,
            'vat_code' => null, 'vat_pct' => null, 'description' => null,
        ]);
        $exporter = new DocumentExporter($this->db(rows: [$row]), $this->defaultsConfig());
        $exported = $exporter->exportDocument($this->headRow())->data['rows'][0];

        foreach (['operation', 'description', 'unit', 'unitPrice'] as $key) {
            $this->assertArrayHasKey($key, $exported, $key);
            $this->assertNull($exported[$key], $key);
        }
        $this->assertSame(['code' => null], $exported['vat']);
        $this->assertSame(1.0, $exported['quantity']);
    }

    /** Řádek bez položky nemá co převzít z karty; textový řádek a kontace výchozí hodnoty nemají. */
    public function testRowNullsFollowTheDefaultRules(): void
    {
        $empty = ['operation' => 'purchase.goods', 'unit' => null, 'unit_code' => null, 'unit_price' => null, 'description' => null];
        $withoutItem = array_merge($this->itemRowRow(), $empty, ['item' => null, 'item_code' => null, 'item_name' => null]);
        $text = array_merge($this->itemRowRow(), $empty, ['row_kind' => 0, 'operation' => null, 'vat_code' => null, 'vat_pct' => null, 'quantity' => null]);
        $contation = array_merge($this->itemRowRow(), $empty, ['acc_side' => 0, 'operation' => 'acc.record', 'vat_code' => null, 'vat_pct' => null]);
        $exporter = new DocumentExporter($this->db(rows: [$withoutItem, $text, $contation]), $this->defaultsConfig());
        $rows = $exporter->exportDocument($this->headRow())->data['rows'];

        foreach (['description', 'unit', 'unitPrice'] as $key) {
            $this->assertArrayNotHasKey($key, $rows[0], "řádek bez položky: {$key}");
        }
        $this->assertSame(['code' => 'highEU', 'pct' => 21.0], $rows[0]['vat']);
        foreach (['operation', 'quantity', 'vat', 'unit', 'unitPrice', 'description'] as $key) {
            $this->assertArrayNotHasKey($key, $rows[1], "textový řádek: {$key}");
        }
        foreach (['vat', 'unit', 'unitPrice', 'description'] as $key) {
            $this->assertArrayNotHasKey($key, $rows[2], "kontace: {$key}");
        }
        $this->assertSame('acc.record', $rows[2]['operation']);
    }

    /** Doklad Bez DPH kódy řádků nenese — `vat.code: null` na něm nevzniká. */
    public function testNoVatDocumentRowsGetNoNullCode(): void
    {
        $row = array_merge($this->itemRowRow(), ['vat_code' => null, 'vat_pct' => null]);
        $exporter = new DocumentExporter($this->db(rows: [$row]), $this->defaultsConfig());
        $exported = $exporter->exportDocument($this->headRow(['vat_mode' => 0]))->data['rows'][0];

        $this->assertArrayNotHasKey('vat', $exported);
    }

    /** U5 (#166): záznam bez hodnoty přirozeného klíče = varování a pole se vynechá. */
    public function testRecordWithoutNaturalKeyIsLeftOutWithWarning(): void
    {
        $row = ['item_code' => null, 'unit_code' => null] + $this->itemRowRow();
        $exporter = new DocumentExporter($this->db(rows: [$row]));
        $c = $exporter->exportDocument($this->headRow(['series_code' => null, 'vat_reg_code' => null]))->data;

        $this->assertArrayNotHasKey('numberSeries', $c);
        $this->assertArrayNotHasKey('registration', $c['vat']);
        $this->assertArrayNotHasKey('item', $c['rows'][0]);
        $this->assertArrayNotHasKey('unit', $c['rows'][0], 'pokyn bere jen systémový kód jednotky — zkratka se nevyváží');
        $warnings = implode("\n", $exporter->getWarnings());
        $this->assertCount(4, $exporter->getWarnings(), $warnings);
        foreach (['číselná řada #2 nemá kód', 'registrace DPH #1 nemá kód', 'položka #11 nemá kód', 'jednotka #3 nemá systémový kód'] as $text) {
            $this->assertStringContainsString($text, $warnings);
        }
    }

    public function testExportAllOrdersByNaturalKeysAndSkipsTrash(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetch')->willReturn(null);
        $db->expects($this->atLeastOnce())->method('fetchAll')->willReturnCallback(function (string $sql) {
            if (str_contains($sql, 'FROM [docs_core_heads] AS [h]')) {
                $this->assertStringContainsString('[h.docState] <> 90', $sql);
                $this->assertStringContainsString('[cd.code] AS [cash_desk_code]', $sql, 'kód pokladny jde z číselníku (#59 D12)');
                $this->assertStringContainsString('LEFT JOIN [economy_codebooks_cash_desks] AS [cd] ON [cd.id] = [h.cash_desk]', $sql);
                // Opravné doklady až za běžnými doklady téhož typu (#92 task B
                // U5) — odkaz se po seedu obnovuje podle čísla původního dokladu.
                $this->assertStringContainsString(
                    'ORDER BY [h.doc_type], [h.corrective], [ns.doc_number_code], [h.sequence_number], [h.doc_number], [h.issue_date], [h.id]',
                    $sql,
                );
                return [];
            }
            return [];
        });

        $this->assertSame([], (new DocumentExporter($db))->exportAll());
    }


    /** Předmět plnění tuzemského přenesení (#89 D10): na řádku i v rekapitulaci, jen když ho nesou. */
    public function testReverseChargeSubjectIsExportedOnRowAndRecap(): void
    {
        $db = $this->db(
            rows: [
                ['vat_code' => 'cz-150', 'reverse_charge_code' => '14'] + $this->itemRowRow(),
                ['id' => 2, 'vat_code' => 'cz-120', 'reverse_charge_code' => null] + $this->itemRowRow(),
            ],
            recap: [
                ['id' => 1, 'doc_head' => 100, 'vat_code' => 'cz-150', 'vat_pct' => '21.00', 'base' => '1500.00',
                    'tax' => '0.00', 'total' => '1500.00', 'is_reverse_pair' => 0, 'order_pos' => 0, 'reverse_charge_code' => '14'],
                ['id' => 2, 'doc_head' => 100, 'vat_code' => 'cz-120', 'vat_pct' => '21.00', 'base' => '1500.00',
                    'tax' => '315.00', 'total' => '1815.00', 'is_reverse_pair' => 0, 'order_pos' => 1, 'reverse_charge_code' => null],
            ],
        );
        $c = (new DocumentExporter($db))->exportDocument($this->headRow())->data;

        $this->assertSame(['code' => 'cz-150', 'pct' => 21.0, 'reverseChargeCode' => '14'], $c['rows'][0]['vat']);
        $this->assertSame(['code' => 'cz-120', 'pct' => 21.0], $c['rows'][1]['vat'], 'řádek bez přenesení beze změny');
        $this->assertSame('14', $c['vatRecap'][0]['reverseChargeCode']);
        $this->assertArrayNotHasKey('reverseChargeCode', $c['vatRecap'][1]);
    }

    /**
     * Datum sazby DPH (#159 D11, U7): přepínač jen mimo automatiku, data jen
     * vyplněná. Doklad v automatice se exportuje beze změny — přesný tvar
     * `dates`, `vat`, řádku i rekapitulace hlídá
     * {@see testReceivedInvoiceMapsToCanonicalAndValidates()}.
     */
    public function testVatRateSourceAndDatesAreExportedOnlyOutsideAutomatic(): void
    {
        $recapRow = ['id' => 1, 'doc_head' => 100, 'vat_code' => 'cz-120', 'vat_pct' => '21.00', 'base' => '1500.00',
            'tax' => '315.00', 'total' => '1815.00', 'is_reverse_pair' => 0, 'order_pos' => 0, 'vat_rate_date' => null];

        // Automatika: žádný z nových klíčů, ani s prázdnými sloupci.
        $db = $this->db(rows: [['vat_rate_date' => null] + $this->itemRowRow()], recap: [$recapRow]);
        $c = (new DocumentExporter($db))->exportDocument($this->headRow())->data;
        $this->assertArrayNotHasKey('rateSource', $c['vat']);
        $this->assertArrayNotHasKey('vatRateDate', $c['dates']);
        $this->assertArrayNotHasKey('rateDate', $c['rows'][0]['vat']);
        $this->assertArrayNotHasKey('rateDate', $c['vatRecap'][0]);

        // Vlastní datum dokladu.
        $c = (new DocumentExporter($db))->exportDocument($this->headRow([
            'vat_rate_source' => 1, 'vat_rate_date' => new \DateTimeImmutable('2012-12-31'),
        ]))->data;
        $this->assertSame('document', $c['vat']['rateSource']);
        $this->assertSame('2012-12-31', $c['dates']['vatRateDate']);
        $this->assertArrayNotHasKey('rateDate', $c['rows'][0]['vat']);

        // Vlastní datum na řádcích: řádek i řádek rekapitulace s datem ho nesou, bez data ne.
        $db = $this->db(
            rows: [
                ['vat_code' => 'cz-120', 'vat_rate_date' => null] + $this->itemRowRow(),
                ['id' => 2, 'vat_code' => 'cz-120', 'vat_pct' => '20.00', 'vat_rate_date' => new \DateTimeImmutable('2012-06-30')] + $this->itemRowRow(),
            ],
            recap: [
                $recapRow,
                ['id' => 2, 'vat_pct' => '20.00', 'order_pos' => 1, 'vat_rate_date' => '2012-06-30'] + $recapRow,
            ],
        );
        $c = (new DocumentExporter($db))->exportDocument($this->headRow(['vat_rate_source' => 2]))->data;
        $this->assertSame('rows', $c['vat']['rateSource']);
        $this->assertArrayNotHasKey('vatRateDate', $c['dates']);
        $this->assertSame(['code' => 'cz-120', 'pct' => 21.0], $c['rows'][0]['vat']);
        $this->assertSame(['code' => 'cz-120', 'pct' => 20.0, 'rateDate' => '2012-06-30'], $c['rows'][1]['vat']);
        $this->assertArrayNotHasKey('rateDate', $c['vatRecap'][0]);
        $this->assertSame('2012-06-30', $c['vatRecap'][1]['rateDate']);

        $schema = (new SchemaValidator(SchemaLoader::default()))->validate($c, 'shpd.docs.document', '1');
        $this->assertSame([], $schema, 'export s daty sazby odpovídá schématu');
    }

    /** `source.extractedAt` nese posun zóny zdroje dat pro ten okamžik (#179 D6). */
    public function testExtractedAtCarriesTheOffsetOfTheDataSourceZone(): void
    {
        date_default_timezone_set('Europe/Prague');
        try {
            $cases = [
                '2026-06-01 08:00:00' => '2026-06-01T08:00:00+02:00',
                '2026-01-15 08:00:00' => '2026-01-15T08:00:00+01:00',
            ];
            foreach ($cases as $stored => $exported) {
                $head = $this->headRow();
                // Databázová vrstva vrací objekt s časem stěny.
                $head['source_extracted_at'] = new \DateTimeImmutable($stored, new \DateTimeZone('UTC'));
                $db = $this->db(
                    rows: [$this->itemRowRow()],
                    recap: [['id' => 1, 'doc_head' => 100, 'vat_code' => 'highEU', 'vat_pct' => '21.00', 'base' => '1500.00',
                             'tax' => '315.00', 'total' => '1815.00', 'is_reverse_pair' => 0, 'order_pos' => 0]],
                );

                $source = (new DocumentExporter($db))->exportDocument($head)->data['source'];

                $this->assertSame($exported, $source['extractedAt'], $stored);
            }
        } finally {
            \Shipard\Core\Time\DataSourceTimeZone::server();
        }
    }
}
