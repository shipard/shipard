<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Export;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Core\Exchange\Export\SetupExporter;

class SetupExporterTest extends TestCase
{
    private function tableDef(string $relPath): TableDefinition
    {
        $path = dirname(__DIR__, 6) . '/modules/' . $relPath;
        return TableDefinition::fromArray(JsoncParser::parseFile($path));
    }

    public function testCostCentersAreCarriedByCode(): void
    {
        // #110 T2: doklady v sadě odkazují na střediska kódem (objekt dimensions).
        $this->assertSame(['table' => 'economy_codebooks_cost_centers'], SetupExporter::TABLES['cost_centers']);
        $this->assertSame(['code'], SetupExporter::upsertKey(
            SetupExporter::TABLES['cost_centers'],
            $this->tableDef('economy/codebooks/tables/economy_codebooks_cost_centers.jsonc'),
        ));
        $schema = JsoncParser::parseFile(dirname(__DIR__, 6) . '/modules/core/exchange/schemas/shpd.dataset.setup.v1.jsonc');
        $this->assertSame(array_keys(SetupExporter::TABLES), $schema['properties']['table']['enum']);
    }

    public function testEveryTableHasExactlyOneSourceOfUpsertKey(): void
    {
        // #166 U7: klíč upsertu je přirozený klíč z definice tabulky; výslovný
        // `key` v mapě jen tam, kde tabulka `exchangeKey` nemá.
        foreach (SetupExporter::TABLES as $section => $spec) {
            $path = glob(dirname(__DIR__, 6) . "/modules/*/*/tables/{$spec['table']}.jsonc")[0] ?? null;
            $this->assertNotNull($path, "{$section}: definice tabulky {$spec['table']}");
            $def = TableDefinition::fromArray(JsoncParser::parseFile($path));

            $this->assertNotSame(
                isset($spec['key']),
                $def->exchangeKey !== null,
                "{$section}: právě jedno z `key` v mapě a `exchangeKey` v definici",
            );
            $this->assertNotSame([], SetupExporter::upsertKey($spec, $def));
        }
        // #166 D16, D17: registrace DPH se páruje kódem, ne (země, název).
        $this->assertSame(
            ['code'],
            SetupExporter::upsertKey(
                SetupExporter::TABLES['vat_registrations'],
                $this->tableDef('economy/codebooks/tables/economy_codebooks_vat_registrations.jsonc'),
            ),
        );
        $this->assertSame(
            ['settings', 'vat_groups_rows'],
            array_keys(array_filter(SetupExporter::TABLES, static fn(array $spec): bool => isset($spec['key']))),
            'výslovný klíč upsertu má jen pseudo-tabulka nastavení a řádky daňové skupiny (tabulka bez přirozeného klíče)',
        );
    }

    public function testCustomVatGroupsAndTheirRowsAreCarried(): void
    {
        // #223 U32, U33: jen vlastní skupiny (bez systémového kódu) a jen
        // jejich řádky; řádek se páruje skupinou, zemí a platností od,
        // která smí být prázdná.
        $this->assertSame(
            ['table' => 'economy_items_vat_groups', 'where' => ['system_code' => null]],
            SetupExporter::TABLES['vat_groups'],
        );
        $rows = SetupExporter::TABLES['vat_groups_rows'];
        $this->assertSame('economy_items_vat_group_rows', $rows['table']);
        $this->assertSame(['vat_group', 'country', 'valid_from'], $rows['key']);
        $this->assertSame(['valid_from'], SetupExporter::nullableKeyColumns($rows));
        $this->assertSame(['vat_group' => 'vat_groups'], $rows['within']);
        $this->assertSame([], SetupExporter::nullableKeyColumns(SetupExporter::TABLES['vat_groups']));
        // Seed čte soubory abecedně — skupiny před řádky.
        $this->assertLessThan(0, strcmp('vat_groups.jsonc', 'vat_groups_rows.jsonc'));

        $tables = [
            'economy_items_vat_groups'     => $this->tableDef('economy/items/tables/economy_items_vat_groups.jsonc'),
            'economy_items_vat_group_rows' => $this->tableDef('economy/items/tables/economy_items_vat_group_rows.jsonc'),
        ];
        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, 'FROM [economy_items_vat_group_rows]')) {
                $this->assertStringContainsString(
                    'WHERE [vat_group] IN (SELECT [id] FROM [economy_items_vat_groups]'
                    . ' WHERE [docState] <> 90 AND [system_code] IS NULL)'
                    . ' ORDER BY [vat_group], [country], [valid_from], [id]',
                    $sql,
                );
                return [
                    new Row(['id' => 31, 'vat_group' => 7, 'country' => 'cz', 'valid_from' => null, 'valid_to' => '2025-12-31', 'vat_code' => 'cz-121']),
                    new Row(['id' => 32, 'vat_group' => 7, 'country' => 'cz', 'valid_from' => '2026-01-01', 'valid_to' => null, 'vat_code' => 'cz-120']),
                ];
            }
            if (str_contains($sql, 'FROM [economy_items_vat_groups]')) {
                $this->assertStringContainsString('WHERE [docState] <> 90 AND [system_code] IS NULL ORDER BY [code], [id]', $sql);
                return [new Row([
                    'id' => 7, 'name' => 'Knihy', 'code' => 'knihy', 'system_code' => null, 'sort_order' => 1000,
                    'source_kind' => null, 'source_ref' => null, 'docState' => 40, 'docStateMain' => 3,
                ])];
            }
            $this->fail("unexpected query: {$sql}");
        });
        $db->method('fetch')->willReturnCallback(static fn(string $sql, int $id): ?Row
            => str_contains($sql, '[economy_items_vat_groups]') && $id === 7 ? new Row(['code' => 'knihy']) : null);

        $exporter = new SetupExporter($db, $tables);
        $records = $exporter->exportAll();

        $this->assertSame(['vat_groups', 'vat_groups_rows'], array_map(static fn($r) => $r->slug, $records));
        $group = $records[0]->data['rows'][0];
        $this->assertSame(['Knihy', 'knihy', null, 40], [$group['name'], $group['code'], $group['system_code'], $group['docState']]);
        $this->assertSame(
            [
                ['vat_group' => 'knihy', 'country' => 'cz', 'valid_from' => null, 'valid_to' => '2025-12-31', 'vat_code' => 'cz-121'],
                ['vat_group' => 'knihy', 'country' => 'cz', 'valid_from' => '2026-01-01', 'valid_to' => null, 'vat_code' => 'cz-120'],
            ],
            $records[1]->data['rows'],
            'řádek bez platnosti od se přenáší — prázdná hodnota je platný klíč',
        );
        $this->assertSame([], $exporter->getWarnings());
    }

    public function testPaymentTerminalsCarryTheCashDeskByCodeAndThePersonByNumber(): void
    {
        // #224 U5: soubor druhého průchodu — pokladna kódem, osoba pro
        // saldokonto číslem osoby. Osoba bez čísla: terminál jde bez ní
        // jako Koncept a export varuje. Brána pokladnu nemá.
        $this->assertSame(
            ['table' => 'economy_codebooks_payment_terminals', 'afterRecords' => true, 'draftWithout' => ['partner']],
            SetupExporter::TABLES['payment_terminals'],
        );
        $this->assertTrue(SetupExporter::isAfterRecords(SetupExporter::TABLES['payment_terminals']));
        $this->assertSame(
            ['payment_terminals'],
            array_keys(array_filter(SetupExporter::TABLES, SetupExporter::isAfterRecords(...))),
            'druhým průchodem se nahrávají jen platební terminály',
        );

        $tables = [
            'economy_codebooks_payment_terminals' => $this->tableDef('economy/codebooks/tables/economy_codebooks_payment_terminals.jsonc'),
            'economy_codebooks_cash_desks'        => $this->tableDef('economy/codebooks/tables/economy_codebooks_cash_desks.jsonc'),
            'base_persons_persons'                => $this->tableDef('base/persons/tables/base_persons_persons.jsonc'),
        ];
        $terminal = static fn(array $over): Row => new Row($over + [
            'notice' => null, 'kind' => 0, 'cash_desk' => 3, 'partner' => 5, 'is_default' => 1,
            'valid_from' => null, 'valid_to' => null, 'sort_order' => 0, 'docState' => 40, 'docStateMain' => 2,
        ]);
        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql) use ($terminal): array {
            if (str_contains($sql, 'FROM [economy_codebooks_cash_desks]')) {
                return [];
            }
            $this->assertStringContainsString(
                'FROM [economy_codebooks_payment_terminals] WHERE [docState] <> 90 ORDER BY [code], [id]',
                $sql,
            );
            return [
                $terminal(['id' => 11, 'code' => 'BRANA', 'name' => 'Brána', 'kind' => 1, 'cash_desk' => null, 'is_default' => 0]),
                $terminal(['id' => 12, 'code' => 'T1', 'name' => 'Terminál 1']),
                $terminal(['id' => 13, 'code' => 'T2', 'name' => 'Terminál 2', 'partner' => 6, 'is_default' => 0]),
                $terminal(['id' => 14, 'code' => 'T3', 'name' => 'Terminál 3', 'partner' => 6, 'docState' => 70]),
                $terminal(['id' => 15, 'code' => 'T4', 'name' => 'Terminál 4', 'partner' => null, 'docState' => 10]),
            ];
        });
        $db->method('fetch')->willReturnCallback(static fn(string $sql, int $id): ?Row => match (true) {
            str_contains($sql, '[economy_codebooks_cash_desks]') => $id === 3 ? new Row(['code' => 'POK']) : null,
            // Osoba 6 číslo nemá.
            str_contains($sql, '[base_persons_persons]') => new Row(['person_id' => $id === 5 ? 'F00005' : '']),
            default => null,
        });

        $exporter = new SetupExporter($db, $tables);
        $records = $exporter->exportAll();

        $this->assertSame(['cash_desks', 'payment_terminals'], array_map(static fn($r) => $r->slug, $records));
        $rows = [];
        foreach ($records[1]->data['rows'] as $row) {
            $rows[$row['code']] = [$row['kind'], $row['cash_desk'], $row['partner'], $row['is_default'], $row['docState']];
            $this->assertArrayNotHasKey('id', $row);
            $this->assertArrayNotHasKey('docStateMain', $row);
        }
        $this->assertSame(
            [
                'BRANA' => [1, null, 'F00005', false, 40],
                'T1'    => [0, 'POK', 'F00005', true, 40],
                'T2'    => [0, 'POK', null, false, 10],
                'T3'    => [0, 'POK', null, true, 70],
                'T4'    => [0, 'POK', null, true, 10],
            ],
            $rows,
        );
        $this->assertSame(
            [
                "setup economy_codebooks_payment_terminals [T2]: 'partner' míří na záznam base_persons_persons #6 bez přirozeného klíče — přenáší se bez něj jako Koncept",
                "setup economy_codebooks_payment_terminals [T3]: 'partner' míří na záznam base_persons_persons #6 bez přirozeného klíče — přenáší se bez něj",
            ],
            $exporter->getWarnings(),
            'sloupec s osobou se nehlásí jako nepřenosný; archivovaný terminál stav nemění',
        );
    }

    public function testPersonStaysOutOfReachForTablesOfTheFirstPass(): void
    {
        // Registrace DPH nese osobu správce daně — tabulka prvního průchodu
        // ji dál nepřenáší (soubory dnešních sad se nemění).
        $tables = [
            'economy_codebooks_vat_registrations' => $this->tableDef('economy/codebooks/tables/economy_codebooks_vat_registrations.jsonc'),
            'base_persons_persons'                => $this->tableDef('base/persons/tables/base_persons_persons.jsonc'),
        ];
        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturn([new Row(['id' => 1, 'code' => 'cz', 'tax_office_person' => 5, 'docState' => 40])]);
        $db->method('fetch')->willReturn(new Row(['person_id' => 'F00005']));

        $records = (new SetupExporter($db, $tables))->exportAll();

        $this->assertArrayNotHasKey('tax_office_person', $records[0]->data['rows'][0]);
    }

    public function testAccountsCarryOnlyNonSystemRows(): void
    {
        // #131 fáze 2a: analytiky založené nad seedem (221xxx pro účet v cizí
        // měně); systémové účty obnoví provisioner, sada je nenese.
        $this->assertSame(
            ['table' => 'economy_accounting_accounts', 'where' => ['is_system' => 0]],
            SetupExporter::TABLES['accounts'],
        );

        $def = $this->tableDef('economy/accounting/tables/economy_accounting_accounts.jsonc');
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('fetchAll')->willReturnCallback(function (string $sql): array {
            $this->assertStringContainsString(
                'FROM [economy_accounting_accounts] WHERE [docState] <> 90 AND [is_system] = 0 ORDER BY [number], [id]',
                $sql,
            );
            return [new Row([
                'id' => 310, 'number' => '221200', 'name' => 'Bankovní účet EUR', 'short_name' => 'BÚ EUR',
                'account_level' => 4, 'g1' => '2', 'g2' => '22', 'g3' => '221', 'account_kind' => 0,
                'costs_type' => null, 'results_type' => null, 'valid_from' => null, 'valid_to' => null,
                'is_system' => 0, 'note' => null, 'docState' => 40, 'docStateMain' => 3,
            ])];
        });

        $records = (new SetupExporter($db, ['economy_accounting_accounts' => $def]))->exportAll();

        $this->assertCount(1, $records);
        $this->assertSame('accounts', $records[0]->slug);
        $row = $records[0]->data['rows'][0];
        $this->assertArrayNotHasKey('id', $row);
        $this->assertSame('221200', $row['number']);
        $this->assertSame(4, $row['account_level']);
        $this->assertSame('221', $row['g3']);
        $this->assertFalse($row['is_system']);
        $this->assertSame(40, $row['docState']);
        $this->assertSame([], (new SetupExporter($db, []))->getWarnings());
    }

    public function testExportsOnlyActiveTablesWithTypedRowsAndNaturalOrder(): void
    {
        $tables = [
            'economy_codebooks_bank_accounts' => $this->tableDef('economy/codebooks/tables/economy_codebooks_bank_accounts.jsonc'),
            'base_registry_binders'           => $this->tableDef('base/registry/tables/base_registry_binders.jsonc'),
        ];

        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))->method('fetchAll')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, '[economy_codebooks_bank_accounts]')) {
                $this->assertStringContainsString('WHERE [docState] <> 90 ORDER BY [code], [id]', $sql);
                return [new Row([
                    'id' => 4, 'code' => 'MAIN', 'name' => 'Hlavní účet', 'notice' => null, 'bank_name' => 'KB',
                    'account_number' => '123456789/0100', 'iban' => 'CZ65…', 'bic' => 'KOMBCZPP', 'currency' => 'czk',
                    'is_default' => 1, 'valid_from' => new \DateTimeImmutable('2024-01-01'), 'valid_to' => null,
                    'sort_order' => '10', 'docState' => 40, 'docStateMain' => 2,
                ])];
            }
            if (str_contains($sql, '[base_registry_binders]')) {
                $this->assertStringContainsString('ORDER BY [name], [id]', $sql);
                return [new Row([
                    'id' => 2, 'name' => 'Smlouvy', 'icon' => 'iconFolder', 'order_pos' => 1, 'notice' => '',
                    'docState' => 40, 'docStateMain' => 2, 'created' => new \DateTimeImmutable('2026-01-01 10:00:00'),
                ])];
            }
            $this->fail("unexpected query: {$sql}");
        });

        $records = (new SetupExporter($db, $tables))->exportAll();

        $this->assertCount(2, $records, 'vat_registrations and mailboxes are not active → skipped');
        $this->assertSame(['bank_accounts', 'binders'], array_map(static fn($r) => $r->slug, $records));

        $bank = $records[0]->data;
        $this->assertSame(SetupExporter::FORMAT, $bank['format']);
        $this->assertSame('bank_accounts', $bank['table']);
        $row = $bank['rows'][0];
        $this->assertArrayNotHasKey('id', $row);
        $this->assertArrayNotHasKey('docStateMain', $row);
        $this->assertSame('MAIN', $row['code']);
        $this->assertTrue($row['is_default'], 'boolean column typed as bool');
        $this->assertSame(10, $row['sort_order'], 'int column typed as int even when MySQL returns a string');
        $this->assertSame('2024-01-01', $row['valid_from']);
        $this->assertNull($row['valid_to']);
        $this->assertSame(40, $row['docState']);

        $binder = $records[1]->data['rows'][0];
        $this->assertArrayNotHasKey('created', $binder, 'audit columns are skipped');
        $this->assertSame('Smlouvy', $binder['name']);
        $this->assertSame(1, $binder['order_pos']);
    }

    public function testReferenceColumnsAreMappedToAccountNumberOrSkipped(): void
    {
        $def = TableDefinition::fromArray([
            'tableId' => 9999,
            'name'    => 'Synthetic',
            'exchangeKey' => 'code',
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'primaryKey' => true, 'autoIncrement' => true],
                ['id' => 'code', 'name' => 'Code', 'type' => 'varchar', 'length' => 20],
                ['id' => 'accounting_account', 'name' => 'Account', 'type' => 'int', 'nullable' => true, 'reference' => 'economy_accounting_accounts'],
                ['id' => 'owner', 'name' => 'Owner', 'type' => 'int', 'nullable' => true, 'reference' => 'base_persons_persons'],
            ],
        ]);

        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturnCallback(static fn(string $sql): array => str_contains($sql, '[economy_codebooks_bank_accounts]')
            ? [new Row(['id' => 1, 'code' => 'A', 'accounting_account' => 9, 'owner' => 5])]
            : []);
        $db->method('fetch')->willReturnCallback(function (string $sql, int $id): ?Row {
            $this->assertStringContainsString('[economy_accounting_accounts]', $sql);
            return $id === 9 ? new Row(['number' => '221100']) : null;
        });

        // Cílová tabulka FK je na zdroji dat vždy aktivní — klíč říká její definice.
        $exporter = new SetupExporter($db, [
            'economy_accounting_accounts'     => $this->tableDef('economy/accounting/tables/economy_accounting_accounts.jsonc'),
            'economy_codebooks_bank_accounts' => $def,
            // Osoby přirozený klíč mají, sada je ale nenese (#166) — FK se dál vynechá.
            'base_persons_persons'            => $this->tableDef('base/persons/tables/base_persons_persons.jsonc'),
        ]);
        $records = $exporter->exportAll();

        $this->assertSame(['accounts', 'bank_accounts'], array_map(static fn($r) => $r->slug, $records));
        $this->assertSame(['code' => 'A', 'accounting_account' => '221100'], $records[1]->data['rows'][0]);
        $this->assertCount(1, $exporter->getWarnings());
        $this->assertStringContainsString("'owner' (FK na base_persons_persons)", $exporter->getWarnings()[0]);
    }

    public function testWorkOrderKindsAndSeriesCarryReferencesByNaturalKey(): void
    {
        // #131 fáze 2b (D29), #166 D17: druh nese řadu dokladů kódem
        // a účet kódem, řada zakázek nese druh názvem; řada bez kódu se nepřenese.
        $tables = [
            'economy_codebooks_bank_accounts'   => $this->tableDef('economy/codebooks/tables/economy_codebooks_bank_accounts.jsonc'),
            'economy_work_orders_kinds'         => $this->tableDef('economy/workOrders/tables/economy_work_orders_kinds.jsonc'),
            'economy_work_orders_number_series' => $this->tableDef('economy/workOrders/tables/economy_work_orders_number_series.jsonc'),
            // Řadu dokladů sada nenese (zakládají ji provisionery), jen na ni odkazuje kódem.
            'docs_core_number_series'           => $this->tableDef('docs/core/tables/docs_core_number_series.jsonc'),
        ];
        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, '[economy_codebooks_bank_accounts]')) {
                return [];
            }
            if (str_contains($sql, '[economy_work_orders_kinds]')) {
                $this->assertStringContainsString('WHERE [docState] <> 90 ORDER BY [name], [id]', $sql);
                return [new Row([
                    'id' => 3, 'name' => 'Správa IT — paušál', 'type' => 'periodic', 'notice' => null,
                    'inv_doc_type' => 'invno', 'inv_number_series' => 7, 'inv_due_days' => 14, 'inv_timing' => 'start',
                    'inv_vat_mode' => 1, 'inv_payment_method' => 1, 'inv_bank_account' => 4,
                    'docState' => 40, 'docStateMain' => 3,
                ])];
            }
            if (str_contains($sql, '[economy_work_orders_number_series]')) {
                $this->assertStringContainsString('ORDER BY [number_code], [id]', $sql);
                return [
                    new Row([
                        'id' => 11, 'kind' => 3, 'name' => 'Bez kódu', 'notice' => null, 'number_code' => null,
                        'number_pattern' => '%4', 'reset_scope' => 'fiscal_year', 'valid_from' => null, 'valid_to' => null,
                        'docState' => 40, 'docStateMain' => 3,
                    ]),
                    new Row([
                        'id' => 12, 'kind' => 3, 'name' => 'Paušály', 'notice' => null, 'number_code' => 'S',
                        'number_pattern' => '%C%4', 'reset_scope' => 'none', 'valid_from' => null, 'valid_to' => null,
                        'docState' => 40, 'docStateMain' => 3,
                    ]),
                ];
            }
            $this->fail("unexpected query: {$sql}");
        });
        $db->method('fetch')->willReturnCallback(static function (string $sql, int $id): ?Row {
            if (str_contains($sql, '[docs_core_number_series]')) {
                return $id === 7 ? new Row(['code' => 'invno']) : null;
            }
            if (str_contains($sql, '[economy_codebooks_bank_accounts]')) {
                return $id === 4 ? new Row(['code' => 'BU1']) : null;
            }
            if (str_contains($sql, '[economy_work_orders_kinds]')) {
                return $id === 3 ? new Row(['name' => 'Správa IT — paušál']) : null;
            }
            return null;
        });

        $exporter = new SetupExporter($db, $tables);
        $records = $exporter->exportAll();

        $this->assertSame(['bank_accounts', 'work_order_kinds', 'work_order_series'], array_map(static fn($r) => $r->slug, $records));
        $kind = $records[1]->data['rows'][0];
        $this->assertSame('invno', $kind['inv_number_series'], 'řada dokladů kódem (#166 D17)');
        $this->assertSame('BU1', $kind['inv_bank_account']);
        $this->assertSame(14, $kind['inv_due_days']);
        $this->assertSame(40, $kind['docState']);

        $series = $records[2]->data['rows'];
        $this->assertCount(1, $series, 'řada bez number_code se nepřenáší');
        $this->assertSame('S', $series[0]['number_code']);
        $this->assertSame('Správa IT — paušál', $series[0]['kind'], 'druh názvem');
        $this->assertSame('none', $series[0]['reset_scope']);
        $this->assertSame(1, count($exporter->getWarnings()));
        $this->assertStringContainsString("záznam #11 nemá klíč 'number_code'", $exporter->getWarnings()[0]);
    }

    public function testAssetCodebooksCarryReferencesByNaturalKey(): void
    {
        // #131 fáze 2c (D39): účetní skupina nese účty osnovy číslem, typ
        // majetku skupinu typů názvem a výchozí účetní skupinu kódem.
        $tables = [
            'economy_accounting_accounts'      => $this->tableDef('economy/accounting/tables/economy_accounting_accounts.jsonc'),
            'economy_assets_accounting_groups' => $this->tableDef('economy/assets/tables/economy_assets_accounting_groups.jsonc'),
            'economy_assets_type_groups'       => $this->tableDef('economy/assets/tables/economy_assets_type_groups.jsonc'),
            'economy_assets_types'             => $this->tableDef('economy/assets/tables/economy_assets_types.jsonc'),
        ];
        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, '[economy_accounting_accounts]')) {
                return [];
            }
            if (str_contains($sql, '[economy_assets_accounting_groups]')) {
                $this->assertStringContainsString('WHERE [docState] <> 90 ORDER BY [code], [id]', $sql);
                return [
                    new Row([
                        'id' => 2, 'code' => '022', 'name' => 'Samostatné movité věci', 'note' => null, 'sort_order' => 20,
                        'account_asset' => 101, 'account_acquisition' => 102, 'account_accumulated' => 103,
                        'account_depreciation' => 104, 'account_disposal' => 105, 'docState' => 40, 'docStateMain' => 3,
                    ]),
                    new Row([
                        'id' => 6, 'code' => '031', 'name' => 'Pozemky', 'note' => null, 'sort_order' => 60,
                        'account_asset' => 106, 'account_acquisition' => 102, 'account_accumulated' => null,
                        'account_depreciation' => null, 'account_disposal' => 105, 'docState' => 40, 'docStateMain' => 3,
                    ]),
                ];
            }
            if (str_contains($sql, '[economy_assets_type_groups]')) {
                $this->assertStringContainsString('WHERE [docState] <> 90 ORDER BY [name], [id]', $sql);
                return [new Row(['id' => 1, 'name' => 'Hmotný majetek', 'note' => null, 'sort_order' => 10, 'docState' => 40, 'docStateMain' => 3])];
            }
            if (str_contains($sql, '[economy_assets_types]')) {
                $this->assertStringContainsString('WHERE [docState] <> 90 ORDER BY [name], [id]', $sql);
                return [new Row([
                    'id' => 5, 'name' => 'Výpočetní technika', 'short_name' => null, 'type_group' => 1, 'note' => null,
                    'sort_order' => 10, 'default_category' => 'tangible', 'default_accounting_group' => 2,
                    'docState' => 40, 'docStateMain' => 3,
                ])];
            }
            $this->fail("unexpected query: {$sql}");
        });
        $db->method('fetch')->willReturnCallback(static function (string $sql, int $id): ?Row {
            if (str_contains($sql, '[economy_accounting_accounts]')) {
                $numbers = [101 => '022100', 102 => '042100', 103 => '082100', 104 => '551100', 105 => '541100', 106 => '031100'];
                return isset($numbers[$id]) ? new Row(['number' => $numbers[$id]]) : null;
            }
            if (str_contains($sql, '[economy_assets_type_groups]')) {
                return $id === 1 ? new Row(['name' => 'Hmotný majetek']) : null;
            }
            if (str_contains($sql, '[economy_assets_accounting_groups]')) {
                return $id === 2 ? new Row(['code' => '022']) : null;
            }
            return null;
        });

        $exporter = new SetupExporter($db, $tables);
        $records = $exporter->exportAll();

        $this->assertSame(
            ['accounts', 'asset_accounting_groups', 'asset_type_groups', 'asset_types'],
            array_map(static fn($r) => $r->slug, $records),
            'pořadí souborů podle SetupExporter::TABLES',
        );
        [$movable, $land] = $records[1]->data['rows'];
        $this->assertSame('022', $movable['code']);
        $this->assertSame(
            ['022100', '042100', '082100', '551100', '541100'],
            [$movable['account_asset'], $movable['account_acquisition'], $movable['account_accumulated'], $movable['account_depreciation'], $movable['account_disposal']],
            'účty osnovy číslem',
        );
        $this->assertSame(20, $movable['sort_order']);
        $this->assertSame(40, $movable['docState']);
        $this->assertNull($land['account_accumulated'], 'pozemky bez oprávek a odpisů zůstávají null');
        $this->assertNull($land['account_depreciation']);

        $this->assertSame('Hmotný majetek', $records[2]->data['rows'][0]['name']);

        $type = $records[3]->data['rows'][0];
        $this->assertSame('Výpočetní technika', $type['name']);
        $this->assertSame('Hmotný majetek', $type['type_group'], 'skupina typů názvem');
        $this->assertSame('022', $type['default_accounting_group'], 'výchozí účetní skupina kódem');
        $this->assertSame('tangible', $type['default_category']);
        $this->assertSame([], $exporter->getWarnings());
    }

    public function testSettingsExportKeepsOnlyPortableKeys(): void
    {
        $def = $this->tableDef('core/system/tables/core_system_settings.jsonc');
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('fetchAll')->willReturnCallback(function (string $sql): array {
            $this->assertStringContainsString('[core_system_settings]', $sql);
            return [
                new Row(['key' => 'app.companyLogo', 'value' => '"logo.png"']),
                new Row(['key' => 'app.icon', 'value' => '{"storedAs":"icon.svg"}']),
                new Row(['key' => 'app.name', 'value' => '"Demo firma"']),
                // Značka převodu hodnot osnovy (#185 D90) patří zdroji dat, ne sadě.
                new Row(['key' => 'core.upgrade.accountChartSeed', 'value' => 'true']),
                new Row(['key' => 'economy.accountChart', 'value' => '"default"']),
                new Row(['key' => 'economy.accountChartSeed', 'value' => 'false']),
                // Id řad dokladů (D42): na jiném zdroji dat neplatí, nastaví je provisionery.
                new Row(['key' => 'economy.assets.accountingSeries', 'value' => '"6"']),
                new Row(['key' => 'economy.fiscalYearStartMonth', 'value' => '1']),
                new Row(['key' => 'economy.vat.filingAccountingSeries', 'value' => '"5"']),
                new Row(['key' => 'economy.vatAgenda', 'value' => 'true']),
                new Row(['key' => 'test.jedna.b', 'value' => '"x"']),
            ];
        });

        $records = (new SetupExporter($db, ['core_system_settings' => $def]))->exportAll();

        $this->assertCount(1, $records);
        $this->assertSame('settings', $records[0]->data['table']);
        $this->assertSame([
            ['key' => 'app.name', 'value' => 'Demo firma'],
            ['key' => 'economy.accountChart', 'value' => 'default'],
            // Doplňování výchozí osnovy nese sada i s hodnotou Ne (#185 D90).
            ['key' => 'economy.accountChartSeed', 'value' => false],
            ['key' => 'economy.fiscalYearStartMonth', 'value' => 1],
            ['key' => 'economy.vatAgenda', 'value' => true],
        ], $records[0]->data['rows'], 'id řad dokladů se nepřenáší (D42)');
        $this->assertFalse(SetupExporter::isPortableSetting(\Shipard\Core\Settings\AccountChartParameters::CONVERTED_MARKER));
        $this->assertFalse(SetupExporter::isPortableSetting('economy.assets.accountingSeries'));
    }

    public function testExcludedSettingsMatchTheClearSettingsOnResetDeclarationsOfModules(): void
    {
        // Jedno místo pravdy = deklarace `clearSettingsOnReset` v module.jsonc
        // (ds-reset je maže s dropnutou tabulkou, #131 D42); exportér moduly
        // v ruce nemá, takže nese kopii — tenhle test ji hlídá.
        $declared = [];
        foreach (ModuleLoader::loadAllModules(new ModulePathResolver([dirname(__DIR__, 6) . '/modules'])) as $module) {
            foreach ($module->clearSettingsOnReset as $item) {
                $declared[$item['key']] = true;
            }
        }
        $declared = array_keys($declared);
        sort($declared);
        $excluded = SetupExporter::SETTINGS_EXCLUDED;
        sort($excluded);

        $this->assertSame($declared, $excluded, 'SetupExporter::SETTINGS_EXCLUDED musí odpovídat clearSettingsOnReset modulů');
    }

    public function testNoActiveTablesYieldsNothing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('fetchAll');

        $this->assertSame([], (new SetupExporter($db, []))->exportAll());
    }
}
