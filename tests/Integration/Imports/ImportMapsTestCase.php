<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaModes;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithoutMaps;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

/**
 * Základ integračních testů převodníku (#185 task U11): snímek syntetické
 * databáze `tests/Fixtures/raw/converter*.sql` načtený `raw-load`, konektor
 * `testSystem` z fixture modulu a cílové záznamy s náhodným prefixem kódu,
 * které test po sobě uklidí.
 */
abstract class ImportMapsTestCase extends RawLayerTestCase
{
    protected const COST_CENTERS = 'economy_codebooks_cost_centers';
    protected const BANK_ACCOUNTS = 'economy_codebooks_bank_accounts';
    protected const ACCOUNTS = 'economy_accounting_accounts';
    protected const FISCAL_YEARS = 'economy_codebooks_fiscal_years';
    protected const FISCAL_MONTHS = 'economy_codebooks_fiscal_months';
    protected const PERSONS = 'base_persons_persons';
    protected const ADDRESSES = 'base_persons_addresses';
    protected const PERSON_BANK_ACCOUNTS = 'base_persons_bank_accounts';
    protected const VAT_REGISTRATIONS = 'economy_codebooks_vat_registrations';
    protected const VAT_REPORT_PERIODS = 'economy_vat_report_periods';

    /** Náhodný prefix kódů středisek a účtů tohoto testu. */
    protected string $prefix;
    protected SourceCode $code;
    protected MapStore $store;

    /** Oblast plánu bez tabulky — parametry zdroje dat (#185 D73). */
    protected const AREA_PARAMETERS = 'parameters';
    /** Parametry oblasti {@see AREA_PARAMETERS}; test, který je mění, je dostane zpět. */
    protected const PARAMETER_KEYS = ['economy.fiscalYearStartMonth', 'economy.homeCurrency', 'economy.vatAgenda'];

    /** Oblasti kroku Úvodní nastavení s tabulkou mimo fiskální roky (#185 D78, D80). */
    protected const AREA_OWN_PERSON = 'ownPerson';
    protected const AREA_VAT_REGISTRATIONS = 'vatRegistrations';

    /** Oblast Pokladny kroku Číselníky (#185 D141) — pokladny testu mají kód `<prefix>K1`… */
    protected const AREA_CASH_DESKS = 'cashDesks';
    protected const CASH_DESKS = 'economy_codebooks_cash_desks';

    /** Oblast kroku Osoby nad tabulkou osob vedle vlastní firmy (#185 D94). */
    protected const AREA_PERSONS = 'persons';

    /** Oblasti kroku Položky (#185 D105). */
    protected const AREA_UNITS = 'units';
    protected const AREA_ITEM_KINDS = 'itemKinds';
    protected const AREA_ITEMS = 'items';
    /** Oblast Daňové skupiny (#223 U34) — zdroj ji neplní, základní skupiny doplní plnič. */
    protected const AREA_VAT_GROUPS = 'vatGroups';
    protected const VAT_GROUPS = 'economy_items_vat_groups';
    protected const UNITS = 'core_units';
    protected const ITEM_KINDS = 'economy_items_kinds';
    protected const ITEMS = 'economy_items';

    /** Oblasti kroku Místa (#185 D121). */
    protected const AREA_PLACE_KINDS = 'placeKinds';
    protected const AREA_PLACES = 'places';
    protected const PLACE_KINDS = 'base_places_kinds';
    protected const PLACES = 'base_places_places';

    /** Oblast Číselné řady kroku Příprava dokladů (#185 D109, D110). */
    protected const AREA_NUMBER_SERIES = 'numberSeries';
    /** Oblast záznamů kroku Doklady (#185 D113) — testy map ji nechávají nerozhodnutou. */
    protected const AREA_DOCUMENTS = 'documents';
    protected const NUMBER_SERIES = 'docs_core_number_series';
    /** Oblast Druhy dokladů kroku Příprava dokladů (#185 D159) — mapu má jen `WithDocKinds`. */
    protected const AREA_DOC_KINDS = 'docKinds';
    protected const DOC_KINDS = 'docs_core_kinds';
    protected const ACCOUNTING_RULES = 'economy_accounting_rules';

    /** Oblasti kroku Účetní rozvrh mimo Účty (#185 D85, D88). */
    protected const AREA_CHART_PARAMETERS = 'chartParameters';
    protected const AREA_BALANCES = 'balances';
    /** Druh osnovy a doplňování výchozí osnovy — test, který je mění, je dostane zpět. */
    protected const CHART_PARAMETER_KEYS = ['economy.accountChart', 'economy.accountChartSeed'];

    /** @var array<string, mixed>|null hodnoty parametrů před testem */
    private ?array $parameterValues = null;

    /** @var array<int, array{docState: int, docStateMain: int}> výchozí řady odložené do archivu po dobu testu */
    private array $setAsideSeries = [];

    /** @var list<int> vlastní firmy zdroje dat, kterým test příznak dočasně sebral */
    private array $releasedOwnPersons = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([MapStore::MAPS, AreaStore::TABLE, self::COST_CENTERS, self::BANK_ACCOUNTS, self::ACCOUNTS] as $table) {
            if (!isset($this->tables[$table])) {
                $this->markTestSkipped("Zdroj dat nemá tabulku {$table} — spusť ds-upgrade.");
            }
        }
        $root = dirname(__DIR__, 3);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));

        $this->prefix = 'T' . strtoupper(bin2hex(random_bytes(3)));
        $this->code = $this->newSource();
        $this->store = new MapStore($this->db);

        // Krok Úvodní nastavení má i oblast Parametry. Testy map a oblastí
        // s tabulkou ji berou jako hotovou (plněná ručně, zamčená) — testy
        // parametrů si ji otevřou přes openParameters().
        $this->parameterValues = (new SettingsStore($this->db))->getMany([...self::PARAMETER_KEYS, ...self::CHART_PARAMETER_KEYS]);
        // Oblast Účty ve způsobu „ze zdroje“ nastavuje „nedoplňovat výchozí
        // osnovu“ (`modeParameters`); sdílený zdroj dat ji doplňuje — testy
        // map a převodu proto začínají s hodnotou, kterou způsob potřebuje.
        (new SettingsStore($this->db))->set('economy.accountChartSeed', false);
        $areas = new AreaStore($this->db);
        // Stejně vlastní firma a registrace DPH — jejich testy si je otevřou
        // přes openAreas() — a v kroku Účetní rozvrh Parametry osnovy
        // a Saldokonta (testy výchozích dat Shipardu), krok Osoby, krok Položky,
        // krok Místa, Druhy dokladů a Číselné řady kroku Příprava dokladů
        // a Pokladny kroku Číselníky (konektor testu mapu pokladen ani druhů
        // dokladů nemá — mají je `WithCashDesks` a `WithDocKinds`).
        foreach ([
            self::AREA_PARAMETERS, self::AREA_OWN_PERSON, self::AREA_VAT_REGISTRATIONS, self::AREA_CHART_PARAMETERS, self::AREA_BALANCES,
            self::AREA_PERSONS, self::AREA_UNITS, self::AREA_ITEM_KINDS, self::AREA_VAT_GROUPS, self::AREA_ITEMS, self::AREA_PLACE_KINDS, self::AREA_PLACES,
            self::AREA_DOC_KINDS, self::AREA_NUMBER_SERIES, self::AREA_CASH_DESKS,
        ] as $area) {
            $areas->setMode($area, AreaMode::Manual, null);
            $areas->setLocked($area, true, null);
        }
    }

    /**
     * Plán hotový až po krok Doklady: kroky s mapami a nastavením jsou
     * hotové a krok s oblastí záznamů čeká na způsob. Testy map a oblastí
     * s tabulkou doklady nepřevádějí, `PlanStatus::isDone()` v nich proto
     * neplatí nikdy.
     */
    protected static function doneUpToRecords(PlanStatus $status): bool
    {
        foreach ($status->steps as $step) {
            $records = false;
            foreach ($step->step->areas as $area) {
                $records = $records || $area->isRecords();
            }
            if ($step->state !== ($records ? StepState::Undecided : StepState::Done)) {
                return false;
            }
        }
        return true;
    }

    /** Oblasti zpět na začátek: bez způsobu a odemčené. */
    protected function openAreas(string ...$areas): void
    {
        $this->db->deleteWhere(AreaStore::TABLE, '[area] IN %in', $areas);
    }

    /**
     * Sdílený zdroj dat testů může vlastní firmu mít — druhou dokument
     * osoby nedovolí. Test, který vlastní firmu zakládá převodem, jí příznak
     * na dobu testu sebere; úklid ho vrátí.
     */
    protected function releaseOwnPerson(): void
    {
        foreach ($this->db->fetchAll('SELECT [id] FROM %n WHERE [is_own] = 1 AND [person_id] NOT LIKE %s', self::PERSONS, $this->prefix . '%') as $row) {
            $this->releasedOwnPersons[] = (int) $row['id'];
        }
        if ($this->releasedOwnPersons !== []) {
            $this->db->updateWhere(self::PERSONS, ['is_own' => 0], '[id] IN %in', $this->releasedOwnPersons);
        }
    }

    /**
     * Oblast Parametry zpět na začátek: bez způsobu, odemčená a s danými
     * hodnotami parametrů (`null` = nerozhodnuto).
     *
     * @param array<string, string|int|bool|null> $values
     */
    protected function openParameters(array $values = []): void
    {
        $settings = new SettingsStore($this->db);
        foreach (self::PARAMETER_KEYS as $key) {
            $settings->set($key, $values[$key] ?? null);
        }
        $this->db->deleteWhere(AreaStore::TABLE, '[area] = %s', self::AREA_PARAMETERS);
    }

    /** @return array<string, mixed> hodnoty parametrů ve zdroji dat */
    protected function parameters(): array
    {
        return (new SettingsStore($this->db))->getMany(self::PARAMETER_KEYS);
    }

    /**
     * Odloží živé řady zdroje dat typů, do kterých konektor testu převádí
     * řady (faktury vydané a přijaté), po dobu testu do archivu — cíl převodu
     * výchozí řady nemá (`ds-upgrade` v režimu převodu je nezakládá), sdílený
     * zdroj dat testů ano, a řada zdroje bez kódu v čísle by se s nimi kryla
     * (`number_collision`, #197 U7). Po testu se vrací do původního stavu.
     */
    protected function setAsideDefaultSeries(): void
    {
        if (!isset($this->tables[self::NUMBER_SERIES])) {
            return;
        }
        $rows = $this->db->fetchAll(
            'SELECT [id], [docState], [docStateMain] FROM %n WHERE [doc_type] IN %in AND [docState] IN %in'
            . ' AND [source_kind] IS NULL AND ([code] IS NULL OR [code] NOT LIKE %s)',
            self::NUMBER_SERIES,
            array_values(TestSystemConnector::SERIES_DOC_TYPES),
            [10, 40, 80],
            $this->prefix . '%',
        );
        foreach ($rows as $row) {
            $this->setAsideSeries[(int) $row['id']] = ['docState' => (int) $row['docState'], 'docStateMain' => (int) $row['docStateMain']];
            $this->db->updateWhere(self::NUMBER_SERIES, ['docState' => 70, 'docStateMain' => 4], '[id] = %i', (int) $row['id']);
        }
    }

    protected function onTearDown(): void
    {
        foreach ($this->setAsideSeries as $id => $state) {
            $this->db->updateWhere(self::NUMBER_SERIES, $state, '[id] = %i AND [docState] = 70', $id);
        }
        $this->setAsideSeries = [];
        if ($this->parameterValues !== null) {
            $settings = new SettingsStore($this->db);
            foreach ($this->parameterValues as $key => $value) {
                $settings->set($key, $value);
            }
        }
        if (isset($this->prefix)) {
            foreach ([self::COST_CENTERS, self::BANK_ACCOUNTS] as $table) {
                $this->db->deleteWhere($table, '[code] LIKE %s', $this->prefix . '_');
            }
            // Pokladny testu a řady, které s nimi vznikly (`cash-<prefix>K1`, bez původu).
            $this->dropCashDesks();
            // Účty fixtury: syntetika + prefix (+ volitelný znak).
            $this->db->deleteWhere(self::ACCOUNTS, '[number] LIKE %s', '___' . $this->prefix . '%');
            // Fiskální roky fixtury (`R22<prefix>`) a jejich měsíce.
            $years = $this->db->fetchAll('SELECT [id] FROM [' . self::FISCAL_YEARS . '] WHERE [name] LIKE %s', 'R__' . $this->prefix);
            $yearIds = array_map(static fn (array $row): int => (int) $row['id'], $years);
            if ($yearIds !== []) {
                $this->db->deleteWhere(self::FISCAL_MONTHS, '[fiscal_year] IN %in', $yearIds);
                $this->db->deleteWhere(self::FISCAL_YEARS, '[id] IN %in', $yearIds);
            }
            // Osoby fixtury (`<prefix>O`, `<prefix>A`…) s adresami a bankovními účty.
            $persons = $this->db->fetchAll('SELECT [id] FROM %n WHERE [person_id] LIKE %s', self::PERSONS, $this->prefix . '%');
            $personIds = array_map(static fn (array $row): int => (int) $row['id'], $persons);
            if ($personIds !== []) {
                $this->db->deleteWhere(self::ADDRESSES, '[person] IN %in', $personIds);
                $this->db->deleteWhere(self::PERSON_BANK_ACCOUNTS, '[person] IN %in', $personIds);
                $this->db->deleteWhere(self::PERSONS, '[id] IN %in', $personIds);
            }
            // Položky, druhy položek a jednotky fixtury (`<prefix>I1`, `<prefix>S`, `<prefix>U`;
            // kód výchozí jednotky je její systémový kód, vlastní jednotka má jen kód).
            foreach ([self::ITEMS => 'code', self::ITEM_KINDS => 'code', self::UNITS => 'code'] as $table => $column) {
                if (isset($this->tables[$table])) {
                    $this->db->deleteWhere($table, '%n LIKE %s', $column, $this->prefix . '%');
                }
            }
            // Místa fixtury (`<prefix>B`, `<prefix>F1`…) a druhy míst testu (`<prefix>b`…).
            // Základní daňová skupina testu (`<prefix>G`) — až po položkách, které ji nesou.
            foreach ([self::PLACES => 'code', self::PLACE_KINDS => 'system_code', self::VAT_GROUPS => 'system_code'] as $table => $column) {
                if (isset($this->tables[$table])) {
                    $this->db->deleteWhere($table, '%n LIKE %s', $column, $this->prefix . '%');
                }
            }
            // Číselné řady fixtury (`<prefix>fv`…) — i výchozí řady typů dokladů testu.
            if (isset($this->tables[self::NUMBER_SERIES])) {
                $this->db->deleteWhere(self::NUMBER_SERIES, '[code] LIKE %s', $this->prefix . '%');
            }
            // Pravidla účtování fixtury (klíč `<prefix>DK1-311`, `<prefix>X-518`)
            // a druhy dokladů (`<prefix>DK1`…).
            if (isset($this->tables[self::ACCOUNTING_RULES])) {
                $this->db->deleteWhere(self::ACCOUNTING_RULES, '[source_ref] LIKE %s', $this->prefix . '%');
            }
            if (isset($this->tables[self::DOC_KINDS])) {
                $this->db->deleteWhere(self::DOC_KINDS, '[code] LIKE %s', $this->prefix . '%');
            }
            // Registrace DPH fixtury (`<prefix>-cz`) a instance tvrzení, které k nim vznikly.
            $registrations = $this->db->fetchAll('SELECT [id] FROM %n WHERE [code] LIKE %s', self::VAT_REGISTRATIONS, $this->prefix . '%');
            $registrationIds = array_map(static fn (array $row): int => (int) $row['id'], $registrations);
            if ($registrationIds !== []) {
                if (isset($this->tables[self::VAT_REPORT_PERIODS])) {
                    $this->db->deleteWhere(self::VAT_REPORT_PERIODS, '[vat_registration] IN %in', $registrationIds);
                }
                $this->db->deleteWhere(self::VAT_REGISTRATIONS, '[id] IN %in', $registrationIds);
            }
        }
        if ($this->releasedOwnPersons !== []) {
            $this->db->updateWhere(self::PERSONS, ['is_own' => 1], '[id] IN %in', $this->releasedOwnPersons);
            $this->releasedOwnPersons = [];
        }
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
        parent::onTearDown();
    }

    private function dropCashDesks(): void
    {
        if (!isset($this->tables[self::CASH_DESKS])) {
            return;
        }
        $desks = $this->db->fetchAll('SELECT [id] FROM %n WHERE [code] LIKE %s', self::CASH_DESKS, $this->prefix . '%');
        $deskIds = array_map(static fn (array $row): int => (int) $row['id'], $desks);
        if ($deskIds === []) {
            return;
        }
        if (isset($this->tables[self::NUMBER_SERIES])) {
            $series = $this->db->fetchAll('SELECT [id] FROM %n WHERE [cash_desk] IN %in', self::NUMBER_SERIES, $deskIds);
            $seriesIds = array_map(static fn (array $row): int => (int) $row['id'], $series);
            if ($seriesIds !== []) {
                if (isset($this->tables['docs_core_number_counters'])) {
                    $this->db->deleteWhere('docs_core_number_counters', '[number_series] IN %in', $seriesIds);
                }
                $this->db->deleteWhere(self::NUMBER_SERIES, '[id] IN %in', $seriesIds);
            }
        }
        $this->db->deleteWhere(self::CASH_DESKS, '[id] IN %in', $deskIds);
    }

    // ── Zdroj a cíl ────────────────────────────────────────────────────────

    /**
     * Načte snímek ze souboru fixtury (`converter.sql`, `converter-next.sql`).
     *
     * @param array<string, string> $replace úpravy fixtury pro tento snímek (změněný název hodnoty)
     * @param array<string, ?string>|null $configFiles konfigurační soubory zdroje v balíku (`null` = na zdroji chyběl)
     */
    protected function loadSnapshot(string $file = 'converter.sql', array $replace = [], ?array $configFiles = null, array $configReasons = []): void
    {
        // `{yy}` — dvojčíslí roku, které cíl dosadí za `%y` vzorce čísla dokladu
        // (popisek z názvu fiskálního roku; název fixtury rokem nezačíná).
        $sql = strtr((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/raw/' . $file), $replace + ['{p}' => $this->prefix, '{yy}' => date('y')]);
        $builder = new RawPackageBuilder(
            $sql . RawPackageBuilder::DUMP_END,
            ['fiscal_years', 'fiscal_months', 'cost_centers', 'bank_accounts', 'docs', 'accounts', 'journal', 'persons', 'person_addresses', 'person_bank_accounts', 'vat_registrations', 'item_types', 'items', 'doc_items', 'number_series', 'places', 'rec_docs', 'rec_doc_rows'],
            $this->code->kind,
            $this->code->id,
        );
        if ($configFiles !== null) {
            $builder->configFiles($configFiles)->configReasons($configReasons);
        }
        [$exit, $display] = $this->runLoad($this->writePackage($builder));
        $this->assertSame(0, $exit, $display);
    }

    /** Středisko v cíli — kandidát návrhu „stejný kód“. */
    protected function targetCostCenter(string $letter, string $name = 'Target cost center'): void
    {
        $this->db->insertRow(self::COST_CENTERS, [
            'code' => $this->prefix . $letter,
            'name' => $name,
            'docState' => 40,
            'docStateMain' => 3,
        ]);
    }

    protected function targetBankAccount(string $letter): void
    {
        $this->db->insertRow(self::BANK_ACCOUNTS, [
            'code' => $this->prefix . $letter,
            'name' => 'Target bank account',
            'currency' => 'czk',
            'docState' => 40,
            'docStateMain' => 3,
        ]);
    }

    /** Účet v cíli — kandidát návrhu „stejný kód“ a cíl položky mapy účtů. */
    protected function targetAccount(string $number, string $name = 'Target account'): void
    {
        $this->db->insertRow(self::ACCOUNTS, [
            'number' => $number,
            'name' => $name,
            'account_level' => 4,
            'g1' => substr($number, 0, 1),
            'g2' => substr($number, 0, 2),
            'g3' => substr($number, 0, 3),
            'docState' => 40,
            'docStateMain' => 3,
        ]);
    }

    /** Název fiskálního roku fixtury v cíli: `R23<prefix>` pro rok 2023. */
    protected function yearName(string $year): string
    {
        return 'R' . substr($year, -2) . $this->prefix;
    }

    /** Fiskální rok v cíli — kandidát návrhu „stejný kód“. */
    protected function targetFiscalYear(string $year): void
    {
        $this->db->insertRow(self::FISCAL_YEARS, [
            'name' => $this->yearName($year),
            'doc_number_prefix' => substr($year, -2),
            'date_begin' => $year . '-01-01',
            'date_end' => $year . '-12-31',
            'currency' => 'czk',
            'docState' => 40,
            'docStateMain' => 3,
        ]);
    }

    /** Číslo účtu fixtury: syntetika + prefix testu. */
    protected function account(string $synthetic): string
    {
        return $synthetic . $this->prefix;
    }

    protected function connectors(): ImportConnectors
    {
        return new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
    }

    /** Konektor testu bez mapy fiskálních roků — oblast, kterou konektor neumí. */
    protected function connectorsWithoutYears(): ImportConnectors
    {
        return new ImportConnectors([TestSystemConnector::KIND => new WithoutMaps(TestSystemConnector::MAP_FISCAL_YEARS)]);
    }

    /** @var array<class-string, ConfigRuntime> */
    private array $connectorConfigs = [];

    /**
     * Konfigurace zdroje dat, která zná konektor testu — sdílený zdroj dat
     * fixture modul konektoru zapnutý nemá. Bere si z ní definici mapy
     * dokument položky (vstupy založení, #185 D127).
     *
     * @param class-string $class třída konektoru bez povinných argumentů konstruktoru
     */
    protected function connectorConfig(string $class = TestSystemConnector::class): ConfigRuntime
    {
        if (!isset($this->connectorConfigs[$class])) {
            $compiled = ConfigRuntime::load($this->realDsPath, 'cs');
            $items = (new \ReflectionProperty(ConfigRuntime::class, 'items'))->getValue($compiled);
            $items[ImportConnectors::CFG_ITEM] = [TestSystemConnector::KIND => ['class' => $class]]
                + (array) ($items[ImportConnectors::CFG_ITEM] ?? []);
            $this->connectorConfigs[$class] = ConfigRuntimeFactory::fromItems($items);
        }
        return $this->connectorConfigs[$class];
    }

    protected function targets(): TargetTables
    {
        return new TargetTables($this->db, $this->tables);
    }

    protected function refresher(?ImportConnectors $connectors = null, ?ConversionPlan $plan = null): MapRefresher
    {
        return new MapRefresher(
            $this->db,
            $this->dsConfig,
            $connectors ?? $this->connectors(),
            $this->targets(),
            $plan ?? ConversionPlan::forDataSource(null, $this->dsConfig),
        );
    }

    /** Způsoby oblastí nad celým plánem doplňku a konektorem testu. */
    protected function areaModes(?ImportConnectors $connectors = null, ?StandardFills $fills = null): AreaModes
    {
        return new AreaModes($this->db, $this->dsConfig, $connectors ?? $this->connectors(), $this->targets(), ConversionPlan::fromConfig(null), $fills);
    }

    // ── Čtení výsledku ─────────────────────────────────────────────────────

    /** @return array<string, mixed> řádek mapy zdroje */
    protected function map(string $mapId): array
    {
        $source = $this->sourceRow($this->code);
        $map = $this->store->findMap((int) $source['id'], $mapId);
        $this->assertNotNull($map, "mapa {$mapId}");
        return $map;
    }

    /**
     * Položky mapy podle klíče bez prefixu testu (`A` = `<prefix>A`,
     * účet `501` = `501<prefix>`).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function entries(string $mapId): array
    {
        $entries = [];
        foreach ($this->store->entriesOf((int) $this->map($mapId)['id']) as $key => $entry) {
            $entries[str_replace($this->prefix, '', (string) $key)] = $entry;
        }
        ksort($entries);
        return $entries;
    }

    /**
     * Rozhodnutí položek zkráceně: písmeno → `stav/akce/cíl/navrhl`.
     *
     * @return array<string, string>
     */
    protected function decisions(string $mapId): array
    {
        return array_map(
            fn (array $entry): string => implode('/', [
                (string) $entry['state'],
                (string) ($entry['action'] ?? '-'),
                $entry['target_ref'] === null ? '-' : str_replace($this->prefix, '', (string) $entry['target_ref']),
                (string) ($entry['proposed_by'] ?? '-'),
            ]),
            $this->entries($mapId),
        );
    }
}
