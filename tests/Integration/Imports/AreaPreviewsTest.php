<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Preview\PlanPreview;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewColumn;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\SettingsRead;
use Shipard\Module\Imports\Core\Ui\AreaTelling;
use Shipard\Module\Imports\Core\Ui\Preview\AreaPreviews;
use Shipard\Module\Imports\Core\Ui\Preview\PreviewContext;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Náhledy oblastí převodu (#185 D99) nad cílovými tabulkami zdroje dat:
 * tabulky ze sloupců deklarace, vlastní firma, souhrn osob, parametry.
 * Náhled čte cíl, ne plán převodu — stav oblasti si test skládá sám; cestu
 * od plánu po stránku ověřuje test stránky.
 */
class AreaPreviewsTest extends ImportMapsTestCase
{
    private const KIND = 'import.testSystem';

    private ConfigRuntime $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        if (!is_array($this->config->cfgItem('imports.core.pageTexts'))) {
            $this->markTestSkipped('Zdroj dat nemá katalog imports.core.pageTexts — spusť ds-upgrade.');
        }
    }

    /** @param array<string, TableDefinition>|null $tables jiné definice tabulek než zdroje dat */
    private function previews(?array $tables = null): AreaPreviews
    {
        return new AreaPreviews(new PreviewContext(
            $this->db,
            $tables ?? $this->tables,
            $this->config,
            'cs',
            new FeedTexts($this->config, 'imports.core.pageTexts', 'cs'),
            new AreaTelling($this->config, 'cs'),
            TestSystemConnector::KIND,
        ));
    }

    private function planArea(string $id): PlanArea
    {
        $area = ConversionPlan::fromConfig($this->config)->area($id);
        $this->assertNotNull($area, $id);
        return $area;
    }

    /** Stav oblasti, ve které Převést nemá co dělat — náhled ukazuje jen cíl. */
    private function areaStatus(PlanArea $area, AreaState $state = AreaState::Ready, AreaMode $mode = AreaMode::Manual, ?SettingsRead $settings = null): AreaStatus
    {
        return new AreaStatus($area, null, $mode, false, null, true, false, null, $state, $settings);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @return array<string, mixed> první blok tabulky
     */
    private static function table(array $blocks): array
    {
        foreach ($blocks as $block) {
            if ($block['type'] === 'table') {
                return $block;
            }
        }
        self::fail('Náhled nemá tabulku: ' . json_encode($blocks, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string, mixed> $table
     * @return array<string, mixed>|null řádek s hodnotou ve sloupci
     */
    private static function row(array $table, string $column, string $value): ?array
    {
        foreach ($table['rows'] as $row) {
            if (($row[$column] ?? null) === $value) {
                return $row;
            }
        }
        return null;
    }

    private function liveRows(string $table, string $where = '1 = 1'): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [docState] NOT IN (70, 90) AND ' . $where, $table);
    }

    private function num(int $value): string
    {
        return number_format($value, 0, ',', "\u{a0}");
    }

    public function testTableShowsTheLiveRowsAndLinksTheConvertedOnes(): void
    {
        $this->targetCostCenter('A', 'Ruční středisko');
        $convertedId = $this->db->insertRow(self::COST_CENTERS, [
            'code' => $this->prefix . 'B', 'name' => 'Převedené středisko', 'docState' => 40, 'docStateMain' => 3,
            'source_kind' => self::KIND, 'source_ref' => $this->prefix . 'B',
        ]);
        // Archivovaný řádek a řádek z jiného zdroje do počtu „ze zdroje“ nepatří.
        $this->db->insertRow(self::COST_CENTERS, [
            'code' => $this->prefix . 'C', 'name' => 'Archivované', 'docState' => 70, 'docStateMain' => 5,
            'source_kind' => self::KIND, 'source_ref' => $this->prefix . 'C',
        ]);
        $this->db->insertRow(self::COST_CENTERS, [
            'code' => $this->prefix . 'D', 'name' => 'Odjinud', 'docState' => 40, 'docStateMain' => 3,
            'source_kind' => 'import.other', 'source_ref' => $this->prefix . 'D',
        ]);

        $blocks = $this->previews()->blocks($this->areaStatus($this->planArea('costCenters')));

        $live = $this->liveRows(self::COST_CENTERS);
        $fromSource = $this->liveRows(self::COST_CENTERS, "[source_kind] = '" . self::KIND . "'");
        $this->assertSame(
            ['type' => 'text', 'text' => "Řádků v cíli: {$this->num($live)}, z toho ze zdroje: {$this->num($fromSource)}. Převést nic nezapíše."],
            $blocks[0],
        );
        $table = self::table($blocks);
        $this->assertSame(
            [['id' => 'code', 'label' => 'Kód', 'link' => true], ['id' => 'name', 'label' => 'Název']],
            $table['columns'],
        );
        $this->assertSame(['code' => $this->prefix . 'A', 'name' => 'Ruční středisko'], self::row($table, 'code', $this->prefix . 'A'));
        $this->assertSame(
            [
                'code' => $this->prefix . 'B',
                'name' => 'Převedené středisko',
                '_action' => ['id' => 'openRecord', 'kind' => 'open_detail', 'target' => ['viewerId' => 'economy.codebooks.costCenters', 'recordId' => $convertedId]],
            ],
            self::row($table, 'code', $this->prefix . 'B'),
        );
        $this->assertNull(self::row($table, 'code', $this->prefix . 'C'));
        $this->assertArrayNotHasKey('_action', (array) self::row($table, 'code', $this->prefix . 'D'));
    }

    public function testFiscalYearsCountTheirMonthsAndTellTheOrigin(): void
    {
        $this->targetFiscalYear('2022');
        $yearId = $this->db->insertRow(self::FISCAL_YEARS, [
            'name' => $this->yearName('2023'), 'doc_number_prefix' => '23', 'date_begin' => '2023-01-01', 'date_end' => '2023-12-31',
            'currency' => 'czk', 'docState' => 40, 'docStateMain' => 3, 'source_kind' => self::KIND, 'source_ref' => $this->prefix . '2023',
        ]);
        foreach ([1, 2, 3] as $month) {
            $this->db->insertRow(self::FISCAL_MONTHS, [
                'fiscal_year' => $yearId, 'period_type' => 1, 'date_begin' => "2023-0{$month}-01", 'date_end' => "2023-0{$month}-28",
                'calendar_year' => 2023, 'calendar_month' => $month, 'locked' => 0,
            ]);
        }

        $table = self::table($this->previews()->blocks($this->areaStatus($this->planArea('fiscalYears'))));

        $this->assertSame(
            ['Název', 'Začátek období', 'Konec období', 'Měsíců', 'Původ'],
            array_column($table['columns'], 'label'),
        );
        $converted = self::row($table, 'name', $this->yearName('2023'));
        $this->assertSame(
            ['01.01.2023', '31.12.2023', '3', 'ze zdroje', 'economy.codebooks.fiscalYears'],
            [
                $converted['date_begin'] ?? null, $converted['date_end'] ?? null,
                $converted['_count_economy_codebooks_fiscal_months'] ?? null, $converted['_origin'] ?? null,
                $converted['_action']['target']['viewerId'] ?? null,
            ],
        );
        $manual = self::row($table, 'name', $this->yearName('2022'));
        $this->assertSame(['0', '', false], [
            $manual['_count_economy_codebooks_fiscal_months'] ?? null, $manual['_origin'] ?? null, isset($manual['_action']),
        ]);
    }

    public function testBankAccountsShowTheAccountOfTheChartWhenTheModuleAddsIt(): void
    {
        $this->targetAccount($this->account('221'), 'Běžný účet');
        $accountId = (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s', self::ACCOUNTS, $this->account('221'));
        $this->targetBankAccount('A');
        $this->targetBankAccount('B');
        $this->db->updateWhere(self::BANK_ACCOUNTS, ['account_number' => '123456789/0100', 'accounting_account' => $accountId], '[code] = %s', $this->prefix . 'A');
        $this->db->updateWhere(self::BANK_ACCOUNTS, ['iban' => 'CZ6508000000192000145399', 'name' => 'Jen IBAN ' . $this->prefix], '[code] = %s', $this->prefix . 'B');
        $this->db->updateWhere(self::BANK_ACCOUNTS, ['name' => 'S číslem ' . $this->prefix], '[code] = %s', $this->prefix . 'A');

        $table = self::table($this->previews()->blocks($this->areaStatus($this->planArea('bankAccounts'))));

        $this->assertSame(
            ['Název', 'Číslo účtu / IBAN', 'Měna', 'Účet v účetnictví'],
            array_column($table['columns'], 'label'),
        );
        $this->assertSame(
            ['name' => 'S číslem ' . $this->prefix, 'account_number' => '123456789/0100', 'currency' => 'czk', 'accounting_account' => $this->account('221') . ' — Běžný účet'],
            self::row($table, 'name', 'S číslem ' . $this->prefix),
        );
        // Bez čísla účtu se vypíše IBAN; bez účtu v účetnictví zůstává buňka prázdná.
        $this->assertSame(
            ['name' => 'Jen IBAN ' . $this->prefix, 'account_number' => 'CZ6508000000192000145399', 'currency' => 'czk', 'accounting_account' => ''],
            self::row($table, 'name', 'Jen IBAN ' . $this->prefix),
        );

        // Zdroj dat bez modulu banky sloupec nemá — náhled ho vynechá.
        $root = dirname(__DIR__, 3);
        $base = TableDefinition::fromArray(JsoncParser::parseFile($root . '/modules/economy/codebooks/tables/' . self::BANK_ACCOUNTS . '.jsonc'));
        $table = self::table($this->previews([self::BANK_ACCOUNTS => $base] + $this->tables)->blocks($this->areaStatus($this->planArea('bankAccounts'))));
        $this->assertSame(['name', 'account_number', 'currency'], array_column($table['columns'], 'id'));
        $this->assertSame(
            ['name' => 'S číslem ' . $this->prefix, 'account_number' => '123456789/0100', 'currency' => 'czk'],
            self::row($table, 'name', 'S číslem ' . $this->prefix),
        );
    }

    public function testBalancesListTheirAccountsAndHaveNoLineage(): void
    {
        $balance = $this->db->fetchRow(
            'SELECT b.[id], b.[name] FROM [economy_accbal_balances] b'
            . ' JOIN [economy_accbal_balance_accounts] a ON a.[balance] = b.[id] AND a.[docState] NOT IN (70, 90)'
            . ' WHERE b.[docState] NOT IN (70, 90) ORDER BY b.[id] LIMIT 1',
        );
        if ($balance === null) {
            $this->markTestSkipped('Zdroj dat nemá saldokonto s účty.');
        }
        $numbers = array_values(array_unique(array_map(
            static fn (array $row): string => (string) $row['account_number'],
            $this->db->fetchAll(
                'SELECT [account_number] FROM [economy_accbal_balance_accounts] WHERE [balance] = %i AND [docState] NOT IN (70, 90) ORDER BY [account_number]',
                (int) $balance['id'],
            ),
        )));

        $blocks = $this->previews()->blocks($this->areaStatus($this->planArea('balances'), mode: AreaMode::Standard));

        // Tabulka saldokont původ záznamu nenese — věta ho nepočítá a řádky nejsou odkazy.
        $this->assertSame("Řádků v cíli: {$this->num($this->liveRows('economy_accbal_balances'))}. Převést nic nezapíše.", $blocks[0]['text']);
        $table = self::table($blocks);
        $this->assertSame(['Název', 'Účty', 'Kategorie úhrady'], array_column($table['columns'], 'label'));
        $row = self::row($table, 'name', (string) $balance['name']);
        $this->assertSame(
            implode(', ', array_slice($numbers, 0, 3)) . (count($numbers) > 3 ? ' +' . (count($numbers) - 3) : ''),
            $row['_list_economy_accbal_balance_accounts'] ?? null,
        );
        $this->assertSame([], array_filter($table['rows'], static fn (array $r): bool => isset($r['_action'])));
    }

    public function testVatRegistrationsShowThePeriodKindByName(): void
    {
        // Správce daně je osoba — náhled ji vypíše slovy, ne číslem (D112).
        $office = $this->db->insertRow(self::PERSONS, [
            'person_id' => $this->prefix . 'Z', 'person_type' => 2, 'full_name' => 'Finanční úřad ' . $this->prefix,
            'last_name' => 'Finanční úřad ' . $this->prefix, 'first_name' => '', 'is_own' => 0, 'docState' => 40, 'docStateMain' => 3,
        ]);
        $this->db->insertRow(self::VAT_REGISTRATIONS, [
            'code' => $this->prefix . '-cz', 'name' => 'Registrace ' . $this->prefix, 'vat_id' => 'CZ12345678', 'country' => 'cz',
            'tax_period_kind' => 2, 'valid_from' => '2023-01-01', 'tax_office_person' => $office, 'docState' => 40, 'docStateMain' => 3,
        ]);
        $kinds = $this->config->cfgItem('economy.codebooks.vatPeriodKinds');

        $table = self::table($this->previews()->blocks($this->areaStatus($this->planArea('vatRegistrations'))));

        $this->assertSame(
            ['Kód registrace', 'Název', 'DIČ', 'Frekvence přiznání DPH', 'Platí od', 'Platí do', 'Správce daně'],
            array_column($table['columns'], 'label'),
        );
        $this->assertSame(
            [
                'code' => $this->prefix . '-cz', 'name' => 'Registrace ' . $this->prefix, 'vat_id' => 'CZ12345678',
                'tax_period_kind' => (string) $kinds['2']['name'], 'valid_from' => '01.01.2023', 'valid_to' => '',
                'tax_office_person' => $this->prefix . 'Z — Finanční úřad ' . $this->prefix,
            ],
            self::row($table, 'code', $this->prefix . '-cz'),
        );
    }

    public function testLongTableIsCutAfterTwentyRows(): void
    {
        $area = new PlanArea('accounts', 'Účty', self::ACCOUNTS, 'chart', preview: new PlanPreview('table', [
            new PreviewColumn(PreviewColumn::KIND_COLUMN, 'number'),
            new PreviewColumn(PreviewColumn::KIND_COLUMN, 'name'),
        ]));
        $live = $this->liveRows(self::ACCOUNTS);
        if ($live <= PreviewContext::ROWS_SHOWN) {
            $this->markTestSkipped('Zdroj dat má málo účtů.');
        }

        $blocks = $this->previews()->blocks($this->areaStatus($area));

        $this->assertCount(PreviewContext::ROWS_SHOWN, self::table($blocks)['rows']);
        $this->assertSame(['type' => 'hint', 'text' => 'a dalších ' . $this->num($live - PreviewContext::ROWS_SHOWN)], $blocks[2]);
        // Bez vieweru v deklaraci není první sloupec odkaz.
        $this->assertSame(['id' => 'number', 'label' => 'Číslo účtu'], self::table($blocks)['columns'][0]);
    }

    public function testTablePreviewReadsInAFixedNumberOfQueries(): void
    {
        foreach (['2021', '2022', '2023'] as $year) {
            $this->targetFiscalYear($year);
        }
        $queries = 0;
        $connection = $this->db->getDibiConnection();
        $previous = $connection->onEvent;
        $previews = $this->previews();
        $status = $this->areaStatus($this->planArea('fiscalYears'));
        $connection->onEvent[] = static function () use (&$queries): void {
            $queries++;
        };
        try {
            $previews->blocks($status);
        } finally {
            $connection->onEvent = $previous;
        }
        // Počty, řádky a jeden dotaz na sloupec počtu měsíců.
        $this->assertSame(3, $queries);
    }

    public function testOwnCompanyIsShownByItsProperties(): void
    {
        $this->releaseOwnPerson();
        $personId = $this->db->insertRow(self::PERSONS, [
            'person_id' => $this->prefix . 'O', 'person_type' => 2, 'full_name' => 'Naše firma s.r.o.', 'last_name' => 'Naše firma s.r.o.',
            'first_name' => '', 'company_id' => '12345678', 'vat_id' => 'CZ12345678', 'is_own' => 1,
            'docState' => 40, 'docStateMain' => 3, 'source_kind' => self::KIND, 'source_ref' => $this->prefix . 'O',
        ]);
        foreach ([[2, 'Sklad 5, Brno', 1], [1, 'Hlavní 1, Praha', 2]] as [$type, $line, $position]) {
            $this->db->insertRow(self::ADDRESSES, [
                'person' => $personId, 'address_type' => $type, 'display_line' => $line, 'order_pos' => $position,
                'country' => 'cz', 'docState' => 40, 'docStateMain' => 3,
            ]);
        }
        $this->db->insertRow(self::PERSON_BANK_ACCOUNTS, [
            'person' => $personId, 'account_number' => '123/0100', 'currency' => 'czk', 'docState' => 40, 'docStateMain' => 3,
        ]);

        $blocks = $this->previews()->blocks($this->areaStatus($this->planArea('ownPerson'), mode: AreaMode::Source));

        $this->assertSame('Řádků v cíli: 1, z toho ze zdroje: 1. Převést nic nezapíše.', $blocks[0]['text']);
        $this->assertSame(
            [
                'type'   => 'properties',
                'groups' => [['items' => [
                    ['label' => 'Celý název', 'value' => 'Naše firma s.r.o.'],
                    ['label' => 'Kód osoby', 'value' => $this->prefix . 'O'],
                    ['label' => 'IČO', 'value' => '12345678'],
                    ['label' => 'DIČ pro DPH', 'value' => 'CZ12345678'],
                    // Sídlo má přednost před první adresou osoby.
                    ['label' => 'Sídlo', 'value' => 'Hlavní 1, Praha'],
                    ['label' => 'Adresy', 'value' => '2'],
                    ['label' => 'Bankovní účty', 'value' => '1'],
                    ['label' => 'Původ', 'value' => 'ze zdroje'],
                ]]],
            ],
            $blocks[1],
        );

        // Bez vlastní firmy v cíli zůstává jen věta.
        $this->db->updateWhere(self::PERSONS, ['is_own' => 0], '[id] = %i', $personId);
        $this->assertSame(
            [['type' => 'text', 'text' => 'Řádků v cíli: 0, z toho ze zdroje: 0. Oblast zatím nemá způsob.']],
            $this->previews()->blocks($this->areaStatus($this->planArea('ownPerson'), AreaState::Undecided, AreaMode::Undecided)),
        );
    }

    public function testPersonsAreSummedByTypeWithoutTheOwnCompany(): void
    {
        $types = $this->config->cfgItem('base.persons.personTypes');
        $company = (string) $types['2']['name'];
        $summary = function (): array {
            $blocks = $this->previews()->blocks($this->areaStatus($this->planArea('persons'), mode: AreaMode::Source));
            $out = ['sentence' => $blocks[0]['text'], 'rows' => [], 'dependent' => []];
            foreach ($blocks[1]['rows'] ?? [] as $row) {
                $out['rows'][$row['type']] = [(int) $row['total'], (int) $row['lineage'], $row['_action']['target'] ?? null];
            }
            foreach ($blocks[2]['groups'][0]['items'] ?? [] as $item) {
                $out['dependent'][$item['label']] = (int) $item['value'];
            }
            return $out;
        };
        // Vlastní firma zdroje dat po dobu testu vlastní není — do souhrnu patří před zápisem i po něm.
        $this->releaseOwnPerson();
        $before = $summary();

        $person = fn (string $letter, bool $own, ?string $ref): int => $this->db->insertRow(self::PERSONS, [
            'person_id' => $this->prefix . $letter, 'person_type' => 2, 'full_name' => 'Firma ' . $letter, 'last_name' => 'Firma ' . $letter,
            'first_name' => '', 'is_own' => $own ? 1 : 0, 'docState' => 40, 'docStateMain' => 3,
            'source_kind' => $ref === null ? null : self::KIND, 'source_ref' => $ref,
        ]);
        $a = $person('A', false, $this->prefix . 'A');
        $person('B', false, null);
        $own = $person('O', true, $this->prefix . 'O');
        foreach ([$a, $a, $own] as $personId) {
            $this->db->insertRow(self::ADDRESSES, [
                'person' => $personId, 'address_type' => 1, 'display_line' => 'Adresa', 'country' => 'cz', 'docState' => 40, 'docStateMain' => 3,
            ]);
        }
        $this->db->insertRow(self::PERSON_BANK_ACCOUNTS, [
            'person' => $a, 'account_number' => '123/0100', 'currency' => 'czk', 'docState' => 40, 'docStateMain' => 3,
        ]);

        $after = $summary();

        // Dvě firmy přibyly, jedna ze zdroje; vlastní firma a její adresa do souhrnu nepatří.
        $this->assertSame(
            [($before['rows'][$company][0] ?? 0) + 2, ($before['rows'][$company][1] ?? 0) + 1, ['viewerId' => 'base.persons']],
            $after['rows'][$company],
        );
        $this->assertSame(
            ['Adresy' => ($before['dependent']['Adresy'] ?? 0) + 2, 'Bankovní účty' => ($before['dependent']['Bankovní účty'] ?? 0) + 1],
            $after['dependent'],
        );
        $this->assertStringStartsWith('Řádků v cíli: ', $after['sentence']);
        $this->assertStringEndsWith(' Převést nic nezapíše.', $after['sentence']);
    }

    /** Položky (#185 D105): souhrn podle typu, z toho ze zdroje, a účetní položky bez účtu. */
    public function testItemsAreSummedByTypeWithTheAccountingOnesWithoutAnAccount(): void
    {
        $types = $this->config->cfgItem('economy.items.itemTypes');
        [$service, $accounting] = [(string) $types['0']['name'], (string) $types['2']['name']];
        $int = static fn (mixed $value): int => (int) preg_replace('/\D+/u', '', (string) $value);
        $summary = function (?array $tables = null) use ($int): array {
            $blocks = $this->previews($tables)->blocks($this->areaStatus($this->planArea('items'), mode: AreaMode::Source));
            $out = ['sentence' => $blocks[0]['text'], 'columns' => [], 'rows' => [], 'withoutAccount' => 0, 'blocks' => count($blocks)];
            foreach ($blocks as $block) {
                if ($block['type'] === 'table') {
                    $out['columns'] = array_column($block['columns'], 'label');
                    foreach ($block['rows'] as $row) {
                        $out['rows'][$row['type']] = [$int($row['total']), $int($row['lineage']), $row['_action']['target'] ?? null];
                    }
                }
                if ($block['type'] === 'properties') {
                    $item = $block['groups'][0]['items'][0];
                    $this->assertSame('Účetní položky bez účtu v účetnictví', $item['label']);
                    $out['withoutAccount'] = $int($item['value']);
                }
            }
            return $out;
        };
        $before = $summary();

        $kind = fn (int $type): int => (int) $this->db->fetchSingle(
            'SELECT [id] FROM %n WHERE [item_type] = %i ORDER BY [id] LIMIT 1', self::ITEM_KINDS, $type,
        );
        $unit = (int) $this->db->fetchSingle('SELECT [id] FROM %n ORDER BY [id] LIMIT 1', self::UNITS);
        $item = fn (string $code, int $type, ?string $ref, int $state = 40): int => $this->db->insertRow(self::ITEMS, [
            'code' => $this->prefix . $code, 'name' => 'Položka ' . $code, 'item_kind' => $kind($type), 'item_type' => $type,
            'unit' => $unit, 'docState' => $state, 'docStateMain' => $state === 40 ? 3 : 5,
            'source_kind' => $ref === null ? null : self::KIND, 'source_ref' => $ref,
        ]);
        $item('I1', 0, $this->prefix . 'I1');
        $item('I2', 0, null);
        // Dvě účetní položky bez účtu, jedna z nich ze zdroje; archivovaná položka se nepočítá.
        $item('I3', 2, $this->prefix . 'I3');
        $item('I4', 2, null);
        $item('I5', 2, $this->prefix . 'I5', 70);

        $after = $summary();

        $this->assertSame(['Typ položky', 'Počet', 'Ze zdroje'], $after['columns']);
        $this->assertSame(
            [($before['rows'][$service][0] ?? 0) + 2, ($before['rows'][$service][1] ?? 0) + 1, ['viewerId' => 'economy.items']],
            $after['rows'][$service],
        );
        $this->assertSame(
            [($before['rows'][$accounting][0] ?? 0) + 2, ($before['rows'][$accounting][1] ?? 0) + 1, ['viewerId' => 'economy.items']],
            $after['rows'][$accounting],
        );
        $this->assertSame($before['withoutAccount'] + 2, $after['withoutAccount']);
        $this->assertStringStartsWith('Řádků v cíli: ', $after['sentence']);

        // Bez rozšíření účetnictví sloupec účtu není — řádek o účtech chybí, počty zůstávají.
        $root = dirname(__DIR__, 3);
        $base = TableDefinition::fromArray(JsoncParser::parseFile($root . '/modules/economy/items/tables/' . self::ITEMS . '.jsonc'));
        $plain = $summary([self::ITEMS => $base] + $this->tables);
        $this->assertSame([$after['rows'], 0, 2], [$plain['rows'], $plain['withoutAccount'], $plain['blocks']]);
    }

    public function testParametersAreShownAsTheTableOfTheAreaDetail(): void
    {
        $area = $this->planArea(self::AREA_PARAMETERS);
        $diff = SettingsDiff::manual($area->parameters, ['economy.homeCurrency' => 'czk']);

        $blocks = $this->previews()->blocks($this->areaStatus($area, AreaState::ToDecide, AreaMode::Manual, SettingsRead::of($diff)));

        // Oblast `settings` řádky v cíli nemá — věta říká jen, co udělá Převést.
        $this->assertSame(['type' => 'text', 'text' => 'Převést nic nezapíše.'], $blocks[0]);
        $this->assertSame((new AreaTelling($this->config, 'cs'))->settingsTable($diff), $blocks[1]);
        $this->assertSame(
            ['První měsíc fiskálního roku', 'Domácí měna', 'Agenda DPH'],
            array_column($blocks[1]['rows'], 'parameter'),
        );

        // Návrhy zdroje nejdou přečíst — náhled řekne proč.
        $failed = $this->previews()->blocks($this->areaStatus($area, AreaState::Stale, AreaMode::Source, SettingsRead::failed(SettingsRead::UNAVAILABLE, 'Snapshot has no config file.')));
        $this->assertSame('Co Převést udělá, zatím není známo.', $failed[0]['text']);
        $this->assertSame(['hint', 'hint'], array_column(array_slice($failed, 1), 'type'));
        $this->assertSame('Snapshot has no config file.', $failed[2]['text']);
    }

    public function testAccountsAreATreeWithTheOldAccountsOfTheSource(): void
    {
        // #185 D101: účty testu pod syntetikou osnovy zdroje dat, mapa účtů zdroje.
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $map = $this->map(TestSystemConnector::MAP_ACCOUNTS);
        $entries = $this->entries(TestSystemConnector::MAP_ACCOUNTS);

        $target = $this->account('311');
        $this->targetAccount($target, 'Odběratelé testu');
        foreach (['501', '321', '221', '395'] as $key) {
            $this->store->updateEntry((int) $entries[$key]['id'], ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $target]);
        }
        // Návrh bez schválení mezi staré účty nepatří.
        $this->store->updateEntry((int) $entries['799']['id'], ['state' => 'proposed', 'action' => 'map', 'target_ref' => '@' . $target]);
        // Účet, který převod založil: starý účet je klíč, ze kterého vznikl.
        $created = $this->account('518');
        $createdId = $this->db->insertRow(self::ACCOUNTS, [
            'number' => $created, 'name' => 'Ostatní služby', 'account_level' => 4,
            'g1' => '5', 'g2' => '51', 'g3' => '518', 'account_kind' => 2, 'docState' => 40, 'docStateMain' => 3,
            'source_kind' => self::KIND, 'source_ref' => $created,
        ]);
        // Archivovaný účet ve stromu není.
        $this->db->insertRow(self::ACCOUNTS, [
            'number' => $this->account('999'), 'name' => 'Archivovaný', 'account_level' => 4,
            'g1' => '9', 'g2' => '99', 'g3' => '999', 'docState' => 70, 'docStateMain' => 5,
        ]);

        $area = $this->planArea('accounts');
        $this->assertSame('accounts', $area->preview?->kind);
        $status = new AreaStatus($area, null, AreaMode::Standard, false, $map, true, false, null, AreaState::Ready);

        $queries = 0;
        $connection = $this->db->getDibiConnection();
        $previous = $connection->onEvent;
        $previews = $this->previews();
        $connection->onEvent[] = static function () use (&$queries): void {
            $queries++;
        };
        try {
            $blocks = $previews->blocks($status);
        } finally {
            $connection->onEvent = $previous;
        }
        // Počty, účty a položky mapy zmapované na cíl.
        $this->assertSame(3, $queries);

        $total = $this->liveRows(self::ACCOUNTS);
        $lineage = $this->liveRows(self::ACCOUNTS, "[source_kind] = 'import.testSystem'");
        $this->assertSame(
            'Řádků v cíli: ' . $this->num($total) . ', z toho ze zdroje: ' . $this->num($lineage) . '. Převést nic nezapíše.',
            $blocks[0]['text'],
        );

        $tree = $blocks[1];
        $this->assertSame(['tree', 1], [$tree['type'], $tree['expandDepth']]);
        $this->assertSame(
            [['account', 'Účet', true], ['kind', 'Povaha účtu', null], ['origin', 'Původ', null], ['old', 'Staré účty', null]],
            array_map(static fn (array $c): array => [$c['id'], $c['label'], $c['tree'] ?? null], $tree['columns']),
        );
        $this->assertCount($total, $tree['rows']);

        $byNumber = [];
        foreach ($tree['rows'] as $row) {
            $byNumber[$row['cells']['account'][0]['text']] = $row;
        }
        $this->assertArrayNotHasKey($this->account('999'), $byNumber);

        // Zmapovaný účet: rodič je syntetika osnovy, staré účty podle klíče, nejvýš tři.
        $parentOf = fn (string $number): ?int => ((int) $this->db->fetchSingle(
            'SELECT [id] FROM %n WHERE [number] = %s AND [docState] NOT IN (70, 90)',
            self::ACCOUNTS,
            $number,
        )) ?: null;
        $mapped = $byNumber[$target];
        $this->assertSame($parentOf('311'), $mapped['parent']);
        $this->assertSame(
            [['text' => $target, 'class' => 'bold'], ['text' => 'Odběratelé testu']],
            $mapped['cells']['account'],
        );
        $this->assertSame(
            implode(', ', [$this->account('221'), $this->account('321'), $this->account('395')]) . ' +1',
            $mapped['cells']['old'],
        );
        $this->assertArrayNotHasKey('origin', $mapped['cells']);

        // Založený účet: štítek původu, druh názvem, starý účet = klíč zdroje.
        $converted = $byNumber[$created];
        $this->assertSame($createdId, $converted['id']);
        $this->assertSame($parentOf('518'), $converted['parent']);
        $this->assertSame([['text' => 'ze zdroje', 'badge' => 'primary']], $converted['cells']['origin']);
        $this->assertSame('Náklady', $converted['cells']['kind']);
        $this->assertSame($created, $converted['cells']['old']);

        // Systémový účet výchozí osnovy má svůj štítek; kořeny jsou třídy.
        $system = $this->db->fetchSingle('SELECT [number] FROM %n WHERE [is_system] = 1 AND [docState] NOT IN (70, 90) ORDER BY [number] LIMIT 1', self::ACCOUNTS);
        if ($system !== null) {
            $this->assertSame([['text' => 'systémový', 'badge' => 'neutral']], $byNumber[(string) $system]['cells']['origin']);
        }
        $this->assertSame(0, $tree['rows'][0]['depth']);
    }

    public function testAccountsWithoutAMapOfTheSourceHaveNoOldAccounts(): void
    {
        $number = $this->account('311');
        $this->targetAccount($number);

        $blocks = $this->previews()->blocks($this->areaStatus($this->planArea('accounts')));

        $this->assertSame('tree', $blocks[1]['type']);
        foreach ($blocks[1]['rows'] as $row) {
            $this->assertArrayNotHasKey('old', $row['cells']);
        }
        $this->assertContains($number, array_map(static fn (array $row): string => $row['cells']['account'][0]['text'], $blocks[1]['rows']));
    }

    public function testAreaWithoutADeclaredPreviewHasNone(): void
    {
        $area = new PlanArea('costCenters', 'Střediska', self::COST_CENTERS, 'codebooks');

        $this->assertSame([], $this->previews()->blocks($this->areaStatus($area)));
    }
}
