<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Api\JournalEventHandlerLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;
use Shipard\Module\Imports\Core\Areas\Records\RecordConverter;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Imports\Core\Areas\Records\RecordRunOptions;
use Shipard\Module\Imports\Core\Areas\Records\RecordRunResult;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Areas\Standard\ItemKindsFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\UnitsFill;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\RecordFilter;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithCashDesks;
use Shipard\Module\Test\ImportConnector\WithDocKinds;
use Shipard\Module\Test\ImportConnector\WithUnits;

/**
 * Základ testů oblasti záznamů (#185 D113–D119): projde plán převodu nad
 * snímkem fixtury až ke kroku Doklady — roky, účty, bankovní účet,
 * střediska, osoby, jednotky, druhy, položky, řady a registrace DPH jsou
 * převedené ze zdroje a zamčené — a převod dokladů pouští s produkčním
 * zapojením aplikátoru (události dokumentů a účtování).
 *
 * Doklady, které test převede, uklízí {@see onTearDown()} podle původu.
 */
abstract class RecordsTestCase extends ImportMapsTestCase
{
    protected const FY = 'fiscalYears';
    protected const ACC = 'accounts';
    protected const BA = 'bankAccounts';
    protected const CC = 'costCenters';
    protected const KIND = 'import.testSystem';
    protected const USER = 7;
    protected const HEADS = 'docs_core_heads';

    protected ConfigRuntime $config;
    protected DocumentRegistry $documents;
    private ?StandardFills $standardFills = null;
    private ?DocumentEventDispatcher $dispatcher = null;
    /** @var list<string> dočasné seed soubory */
    private array $seedFiles = [];
    /** Konektor s mapou jednotek ({@see WithUnits}, #185 D137) místo konektoru testu. */
    private bool $unitsMap = false;
    /** Konektor s mapou pokladen ({@see WithCashDesks}, #185 D141) místo konektoru testu. */
    private bool $cashDesks = false;
    /** Způsob oblasti Pokladny v {@see prepareDocuments()}: „ze zdroje“, nebo „nepřevádí se“. */
    protected AreaMode $cashDesksMode = AreaMode::Source;
    /** Konektor s mapou druhů dokladů ({@see WithDocKinds}, #185 D159) místo konektoru testu. */
    private ?WithDocKinds $docKinds = null;
    /** Způsob oblasti Druhy dokladů v {@see prepareDocuments()}: „ze zdroje“, nebo „nepřevádí se“. */
    protected AreaMode $docKindsMode = AreaMode::Source;

    protected function connectors(): ImportConnectors
    {
        return match (true) {
            $this->unitsMap => new ImportConnectors([TestSystemConnector::KIND => new WithUnits()]),
            $this->cashDesks => new ImportConnectors([TestSystemConnector::KIND => new WithCashDesks()]),
            $this->docKinds !== null => new ImportConnectors([TestSystemConnector::KIND => $this->docKinds]),
            default => parent::connectors(),
        };
    }

    /** Od teď má zdroj mapu jednotek a řádky dokladů nesou jednotku odkazem na ni. */
    protected function useUnitsMap(): void
    {
        $this->unitsMap = true;
        $this->config = $this->connectorConfig(WithUnits::class);
    }

    /**
     * Od teď má zdroj mapu pokladen a tři faktury fixtury jsou zaplacené
     * hotově. Převod oblastí běží s událostmi dokumentů jako v produkci —
     * řady pokladně zakládá handler při jejím uložení (D143).
     */
    protected function useCashDesks(): void
    {
        $this->cashDesks = true;
        $this->config = $this->connectorConfig(WithCashDesks::class);
    }

    /**
     * Od teď má zdroj mapu druhů dokladů s pravidly účtování, druh položky
     * `X` pravidlo, řady druh odkazem a doklady řady `N1` druh (#185 D157,
     * D159–D161).
     */
    protected function useDocKinds(?WithDocKinds $connector = null): void
    {
        $this->docKinds = $connector ?? new WithDocKinds();
        $this->config = $this->connectorConfig(WithDocKinds::class);
    }

    /** Zpět na konektor testu — bez map jednotek, pokladen a druhů dokladů. */
    protected function useTestConnector(): void
    {
        $this->unitsMap = false;
        $this->cashDesks = false;
        $this->docKinds = null;
        $this->config = $this->connectorConfig();
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::HEADS, RecordStore::TABLE, self::UNITS, self::ITEM_KINDS, self::ITEMS, self::NUMBER_SERIES, self::VAT_REGISTRATIONS] as $table) {
            if (!isset($this->tables[$table])) {
                $this->markTestSkipped("Zdroj dat nemá tabulku {$table} — spusť ds-upgrade.");
            }
        }
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, self::modules());
        $this->setAsideDefaultSeries();
    }

    protected function onTearDown(): void
    {
        foreach ($this->seedFiles as $file) {
            @unlink($file);
        }
        if (isset($this->prefix)) {
            $this->dropDocuments();
            // Čítače řad testu — řady samy uklízí rodič.
            $series = $this->db->fetchAll('SELECT [id] FROM %n WHERE [code] LIKE %s', self::NUMBER_SERIES, $this->prefix . '%');
            if ($series !== [] && isset($this->tables['docs_core_number_counters'])) {
                $this->db->deleteWhere('docs_core_number_counters', '[number_series] IN %in', array_map(static fn (array $row): int => (int) $row['id'], $series));
            }
        }
        parent::onTearDown();
    }

    /** Smaže doklady, které test převedl — s řádky, rekapitulací DPH, deníkem a saldokontem. */
    protected function dropDocuments(): void
    {
        $heads = $this->db->fetchAll(
            'SELECT [id] FROM %n WHERE [source_kind] = %s AND [source_ref] LIKE %s',
            self::HEADS,
            self::KIND,
            $this->prefix . '%',
        );
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $heads);
        if ($ids === []) {
            return;
        }
        foreach (['economy_accbal_ledger', 'economy_accounting_journal', 'docs_core_vat_recap', 'docs_core_rows'] as $table) {
            if (isset($this->tables[$table])) {
                $this->db->deleteWhere($table, '[doc_head] IN %in', $ids);
            }
        }
        $this->db->deleteWhere(self::HEADS, '[id] IN %in', $ids);
    }

    private static function modules(): ModulePathResolver
    {
        return new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
    }

    // ── zapojení ────────────────────────────────────────────────────────────

    /** Plniče nad daty testu: jedna jednotka a dva systémové druhy. */
    protected function fills(): StandardFills
    {
        return $this->standardFills ??= StandardFills::default()
            ->with(StandardFills::UNITS, new UnitsFill($this->seedFile([
                ['system_code' => $this->prefix . 'U', 'name' => 'Jednotka testu', 'shortcut' => 'jt'],
            ])))
            ->with(StandardFills::ITEM_KINDS, new ItemKindsFill($this->seedFile([
                ['system_code' => $this->prefix . 'S', 'name' => 'Služba testu', 'item_type' => 0],
                ['system_code' => $this->prefix . 'A', 'name' => 'Účetní položka testu', 'item_type' => 2],
            ])));
    }

    /**
     * Seed soubory plničů testu — pro proces mimo test (úloha na pozadí),
     * který si plniče staví sám.
     *
     * @return array{units: string, itemKinds: string}
     */
    protected function fillSeeds(): array
    {
        $this->fills();
        return ['units' => $this->seedFiles[0], 'itemKinds' => $this->seedFiles[1]];
    }

    /** @param list<array<string, mixed>> $entries */
    private function seedFile(array $entries): string
    {
        $file = sys_get_temp_dir() . '/shpd_records_' . $this->prefix . '_' . count($this->seedFiles) . '.jsonc';
        file_put_contents($file, (string) json_encode($entries));
        return $this->seedFiles[] = $file;
    }

    protected function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    protected function converter(?ImportConnectors $connectors = null): AreaConverter
    {
        return new AreaConverter(
            $this->db,
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            $this->plan(),
            $connectors ?? $this->connectors(),
            $this->cashDesks ? $this->dispatcher() : null,
            $this->fills(),
        );
    }

    /** Události dokumentů s účtováním — jako produkční zapojení převodu záznamů. */
    protected function dispatcher(): DocumentEventDispatcher
    {
        if ($this->dispatcher === null) {
            $dibi = $this->db->getDibiConnection();
            $journal = JournalEventHandlerLoader::load($this->dsConfig, self::modules(), $dibi, $this->config);
            $this->dispatcher = DocumentEventHandlerLoader::load($this->dsConfig, self::modules(), $dibi, $this->config, $journal);
        }
        return $this->dispatcher;
    }

    /** @param (\Closure(RecordFormat): RecordFormat)|null $wrap obal formátu (test, který formát sleduje) */
    protected function recordConverter(?ImportConnectors $connectors = null, ?\Closure $wrap = null): RecordConverter
    {
        $context = new RecordFormatContext($this->db, $this->config, $this->dsConfig, $this->documents, $this->tables, $this->dispatcher());
        $formats = $this->recordFormats();
        return new RecordConverter(
            $this->db,
            $this->config,
            $this->dsConfig,
            $this->tables,
            $this->plan(),
            $connectors ?? $this->connectors(),
            $this->converter($connectors),
            static function (PlanArea $area) use ($context, $wrap, $formats): RecordFormat {
                $format = $formats->create((string) $area->format, $context);
                return $wrap === null ? $format : $wrap($format);
            },
        );
    }

    /** Formáty záznamů zdroje dat — z jeho zkompilované konfigurace (přepsatelné v testech). */
    protected function recordFormats(): RecordFormats
    {
        $formats = RecordFormats::fromConfig($this->config);
        $this->assertNotNull($formats, 'zdroj dat nemá cfgItem formátů záznamů — pusť ds-upgrade');
        return $formats;
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    protected function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    protected function sourceId(): int
    {
        return (int) $this->sourceRow($this->code)['id'];
    }

    // ── průchod plánem ─────────────────────────────────────────────────────

    /**
     * Snímek načtený a plán převedený až ke kroku Doklady; oblast dokladů
     * je ve způsobu „ze zdroje“.
     *
     * - účty: všech šest účtů zdroje založených,
     * - bankovní účty: `Y` založený, ostatní se nepřevádějí,
     * - pokladny (jen s {@see useCashDesks()}): `K1` založená, `K2`
     *   založená v archivu, `K3` se nepřevádí — nebo celá oblast
     *   „nepřevádí se“ ({@see $cashDesksMode}),
     * - střediska podle `$costCenters`: „ze zdroje“ (`A`, `B` založená),
     *   nebo „nepřevádí se“,
     * - osoby: `A`, `B`, `C` podle návrhů; `LONG` založit nejde a nepřevádí se,
     * - druhy dokladů (jen s {@see useDocKinds()}): podle návrhů — `DK1`,
     *   `DK3` s pravidlem, `DK2` v archivu —, nebo celá oblast „nepřevádí
     *   se“ ({@see $docKindsMode}),
     * - řady: `N1`–`N3` založené, ostatní se nepřevádějí,
     * - registrace DPH podle návrhů.
     *
     * @param array<string, string> $replace úpravy fixtury snímku
     * @param array<string, mixed> $options volby konektoru (`config/options.json`)
     */
    protected function prepareDocuments(AreaMode $costCenters = AreaMode::Source, array $replace = [], array $options = []): void
    {
        $this->loadSnapshot('converter.sql', $replace, $options === [] ? null : [TestSystemConnector::OPTIONS_FILE => (string) json_encode($options)]);
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId());
        $this->openAreas(self::AREA_PERSONS, self::AREA_UNITS, self::AREA_ITEM_KINDS, self::AREA_ITEMS, self::AREA_NUMBER_SERIES, self::AREA_VAT_REGISTRATIONS);
        if ($this->cashDesks) {
            $this->openAreas(self::AREA_CASH_DESKS);
        }
        if ($this->docKinds !== null) {
            $this->openAreas(self::AREA_DOC_KINDS);
        }
        $this->refresh();

        // Úvodní nastavení a Účetní rozvrh.
        $this->mode(self::FY, AreaMode::Source);
        $this->finish(self::FY);
        $this->mode(self::ACC, AreaMode::Source);
        foreach ($this->entries(self::ACC) as $entry) {
            $this->decideEntry(self::ACC, $entry, 'create');
        }
        $this->finish(self::ACC);

        // Číselníky a Osoby.
        $this->mode(self::BA, AreaMode::Source);
        foreach ($this->entries(self::BA) as $key => $entry) {
            $this->decideEntry(self::BA, $entry, $key === 'Y' ? 'create' : 'skip');
        }
        $this->finish(self::BA);
        if ($this->cashDesks) {
            $this->mode(self::AREA_CASH_DESKS, $this->cashDesksMode);
            if ($this->cashDesksMode === AreaMode::Source) {
                $this->approve(self::AREA_CASH_DESKS);
                $this->finish(self::AREA_CASH_DESKS);
            } else {
                (new AreaStore($this->db))->setLocked(self::AREA_CASH_DESKS, true, self::USER);
            }
        }
        $this->mode(self::CC, $costCenters);
        if ($costCenters === AreaMode::Source) {
            $this->approve(self::CC);
            $this->finish(self::CC);
        } else {
            (new AreaStore($this->db))->setLocked(self::CC, true, self::USER);
        }
        $this->mode(self::AREA_PERSONS, AreaMode::Source);
        $this->approve(self::AREA_PERSONS, skipUnmapped: true);
        $this->finish(self::AREA_PERSONS);

        // Položky: jednotky a druhy výchozími daty testu, položky ze zdroje.
        $this->mode(self::AREA_UNITS, AreaMode::Standard);
        if ($this->unitsMap) {
            // Mapa jednotek: jednotka se stejným kódem na výchozí, vlastní
            // jednotka `os` založená, ostatní se nepřevádějí.
            $this->convertClean(self::AREA_UNITS);
            $this->refresh();
            $this->approve(self::AREA_UNITS);
            foreach ($this->entries(self::AREA_UNITS) as $key => $entry) {
                if ((string) $entry['state'] === 'unmapped') {
                    $this->decideEntry(self::AREA_UNITS, $entry, $key === 'os' ? 'create' : 'skip');
                }
            }
        }
        $this->finish(self::AREA_UNITS);
        $this->mode(self::AREA_ITEM_KINDS, AreaMode::Standard);
        $this->convertClean(self::AREA_ITEM_KINDS);
        $this->refresh();
        $this->approve(self::AREA_ITEM_KINDS);
        $this->decideEntry(self::AREA_ITEM_KINDS, $this->entries(self::AREA_ITEM_KINDS)['X'], 'create');
        $this->finish(self::AREA_ITEM_KINDS);
        $this->mode(self::AREA_ITEMS, AreaMode::Source);
        $this->approve(self::AREA_ITEMS);
        $this->finish(self::AREA_ITEMS);

        // Příprava dokladů.
        if ($this->docKinds !== null) {
            $this->mode(self::AREA_DOC_KINDS, $this->docKindsMode);
            if ($this->docKindsMode === AreaMode::Source) {
                $this->approve(self::AREA_DOC_KINDS);
                $this->finish(self::AREA_DOC_KINDS);
            } else {
                (new AreaStore($this->db))->setLocked(self::AREA_DOC_KINDS, true, self::USER);
            }
        }
        $this->mode(self::AREA_NUMBER_SERIES, AreaMode::Source);
        $this->approve(self::AREA_NUMBER_SERIES, skipUnmapped: true);
        $this->finish(self::AREA_NUMBER_SERIES);
        $this->mode(self::AREA_VAT_REGISTRATIONS, AreaMode::Source);
        $this->approve(self::AREA_VAT_REGISTRATIONS);
        $this->finish(self::AREA_VAT_REGISTRATIONS);

        $this->mode(self::AREA_DOCUMENTS, AreaMode::Source);
    }

    protected function refresh(): void
    {
        $this->refresher()->refresh($this->code);
    }

    protected function mode(string $areaId, AreaMode $mode): void
    {
        $this->areaModes(null, $this->fills())->change($areaId, $mode, self::USER);
        $this->refresh();
    }

    /** Schválí návrhy mapy; položku bez návrhu podle `$skipUnmapped` nepřevádí. */
    protected function approve(string $mapId, bool $skipUnmapped = false): void
    {
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $map = $this->map($mapId);
        foreach ($this->entries($mapId) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            } elseif ($skipUnmapped && (string) $entry['state'] === 'unmapped') {
                $decisions->skip($entry, self::USER);
            }
        }
    }

    /**
     * Rozhodnutí položky mapy zapsané napřímo — i u zamčené oblasti.
     *
     * @param array<string, mixed> $entry
     */
    protected function decideEntry(string $mapId, array $entry, ?string $action, ?string $target = null): void
    {
        $this->store->updateEntry((int) $entry['id'], [
            'state' => $action === null ? 'unmapped' : 'approved',
            'action' => $action,
            'target_ref' => $target === null ? null : '@' . $target,
        ]);
    }

    protected function convertClean(string $areaId): AreaConvertResult
    {
        $result = $this->converter()->convert($this->source(), $areaId);
        $findings = array_map(static fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . $finding->key . ': ' . $finding->message, $result->findings);
        $this->assertNull($result->refused, $areaId . ' odmítnuto: ' . (string) $result->refused);
        $this->assertTrue($result->isClean(), $areaId . ': ' . implode(' | ', $findings));
        return $result;
    }

    /** Volby konektoru: `$count` generovaných dokladů s klíči `<prefix>GEN-…`. */
    protected function generated(int $count): array
    {
        return [TestSystemConnector::OPTION_RECORDS_GENERATE => $count, TestSystemConnector::OPTION_RECORDS_PREFIX => $this->prefix];
    }

    /**
     * Úprava fixtury: potvrzený doklad `R4` je hotový a má vlastní účet —
     * konektor ho neblokuje.
     *
     * @return array<string, string>
     */
    protected function r4Done(): array
    {
        return [
            "'{p}R4','1{yy}0002','FV','confirmed',1,'2023-04-10',2,NULL,NULL,"
                => "'" . $this->prefix . "R4','1" . date('y') . "0002','FV','done',1,'2023-04-10',2,NULL,2,",
        ];
    }

    /** Oblast převedená bez nálezů a zamčená. */
    protected function finish(string $areaId): void
    {
        $this->convertClean($areaId);
        (new AreaStore($this->db))->setLocked($areaId, true, self::USER);
    }

    // ── převod dokladů ─────────────────────────────────────────────────────

    protected function runRecords(bool $check = false, ?RecordFilter $filter = null, ?ImportConnectors $connectors = null, ?\Closure $progress = null): RecordRunResult
    {
        return $this->recordConverter($connectors)->run(
            $this->source(),
            self::AREA_DOCUMENTS,
            new RecordRunOptions($check, $filter ?? new RecordFilter()),
            $progress,
        );
    }

    protected function documentsArea(): AreaStatus
    {
        $area = $this->converter()->status($this->source())->area(self::AREA_DOCUMENTS);
        $this->assertNotNull($area);
        return $area;
    }

    /**
     * Výsledky po záznamech pod klíčem bez prefixu (`R1`).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function results(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM %n WHERE [source] = %i AND [area] = %s ORDER BY [source_key]',
            RecordStore::TABLE,
            $this->sourceId(),
            self::AREA_DOCUMENTS,
        );
        $results = [];
        foreach ($rows as $row) {
            $results[$this->short((string) $row['source_key'])] = $row;
        }
        return $results;
    }

    /** @return array<string, string> klíč bez prefixu → stav výsledku */
    protected function states(): array
    {
        return array_map(static fn (array $row): string => (string) $row['state'], $this->results());
    }

    /**
     * Doklady převedené testem pod klíčem bez prefixu.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function heads(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM %n WHERE [source_kind] = %s AND [source_ref] LIKE %s ORDER BY [id]',
            self::HEADS,
            self::KIND,
            $this->prefix . '%',
        );
        $heads = [];
        foreach ($rows as $row) {
            $heads[$this->short((string) $row['source_ref'])] = $row;
        }
        return $heads;
    }

    /**
     * Nálezy nebo poznámky výsledku jako `kód: text`.
     *
     * @param array<string, mixed> $result řádek výsledku
     * @return list<string>
     */
    protected static function entriesOf(array $result, string $column = 'findings'): array
    {
        $entries = is_string($result[$column] ?? null) ? json_decode($result[$column], true) : null;
        return array_map(
            static fn (array $entry): string => $entry['code'] . ': ' . $entry['message'],
            is_array($entries) ? $entries : [],
        );
    }

    protected function short(string $key): string
    {
        return str_starts_with($key, $this->prefix) ? substr($key, strlen($this->prefix)) : $key;
    }
}
