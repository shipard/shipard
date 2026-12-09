<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Docs\Core\NumberSeriesProvisioner;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Standard\NumberSeriesFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Krok **Příprava dokladů**, oblast **Číselné řady** (#185 D109, D110,
 * tasks/import-docs-prep.md U3): řady zdroje jako mapa s klíčem id řady,
 * způsob „ze zdroje“ (řady vznikají cestou dokumentu řady s původem)
 * a „výchozí Shipardu“ (výchozí řady typů, řady zdroje se na ně mapují).
 *
 * Sdílený zdroj dat testů řadu každého typu má. Řady faktur test po svou
 * dobu odloží do archivu — cíl převodu výchozí řady nemá a řady zdroje bez
 * kódu v čísle by se s nimi kryly (#197 U7). Plnič „výchozí Shipardu“ proto
 * běží nad vlastními typy dokladů s prefixem testu (`<prefix>fv`,
 * `<prefix>fp` a vázaný `<prefix>cash`); skutečné typy kryjí unit testy
 * provisioneru a plniče.
 *
 * Řady zdroje (klíč `<prefix>N1`…, kód v cíli z hodnot konektoru):
 *   N1  faktury vydané, kód `<prefix>fv` — používaná od roku 2022
 *   N2  druhá řada faktur vydaných, kód v čísle `2` — používaná v roce 2024
 *   N3  faktury přijaté, kód `<prefix>fp` — používaná v roce 2023
 *   N4  zrušená řada — používaná jen v roce 2022
 *   N5  řada typu, který Shipard nemá — používaná v roce 2024, blokovaná
 *   N6  řada typu, který Shipard nemá — nikdy nepoužitá, blokovaná
 */
class NumberSeriesAreaTest extends ImportMapsTestCase
{
    private const AREA = self::AREA_NUMBER_SERIES;
    private const STEP = 'docsPrep';
    private const KIND = 'import.testSystem';
    private const USER = 7;
    /** Oblasti předchozích kroků, které základ testů nezamyká. */
    private const EARLIER_AREAS = ['fiscalYears', 'accounts', 'bankAccounts', 'costCenters'];

    private ConfigRuntime $config;
    private DocumentRegistry $documents;
    private ?StandardFills $standardFills = null;
    private ?string $fillConfigDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->tables[self::NUMBER_SERIES])) {
            $this->markTestSkipped('Zdroj dat nemá tabulku ' . self::NUMBER_SERIES . '.');
        }
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
        $this->setAsideDefaultSeries();
    }

    protected function onTearDown(): void
    {
        try {
            if ($this->fillConfigDir !== null) {
                @unlink($this->fillConfigDir . '/config/configuration/compiled.cs.json');
                @rmdir($this->fillConfigDir . '/config/configuration');
                @rmdir($this->fillConfigDir . '/config');
                @rmdir($this->fillConfigDir);
            }
        } finally {
            parent::onTearDown();
        }
    }

    // ── fixture ─────────────────────────────────────────────────────────────

    /**
     * Plnič řad nad typy dokladů testu: dva nevázané typy a jeden vázaný na
     * pokladnu, který řadu nedostane.
     */
    private function fills(): StandardFills
    {
        if ($this->standardFills !== null) {
            return $this->standardFills;
        }
        $this->fillConfigDir = sys_get_temp_dir() . '/shpd_series_' . $this->prefix;
        mkdir($this->fillConfigDir . '/config/configuration', 0755, true);
        file_put_contents(
            $this->fillConfigDir . '/config/configuration/compiled.cs.json',
            (string) json_encode(['_meta' => ['language' => 'cs'], 'items' => ['docs.core.docTypes' => [
                $this->prefix . 'fv' => ['name' => 'Faktura testu', 'doc_number_pattern_default' => '%D%y%4'],
                $this->prefix . 'cash' => ['name' => 'Pokladní doklad testu', 'series_binding' => 'cash_desk'],
                $this->prefix . 'fp' => ['name' => 'Přijatá faktura testu', 'doc_number_pattern_default' => '%D%y%4'],
            ]]]),
        );
        return $this->standardFills = StandardFills::default()
            ->with(StandardFills::NUMBER_SERIES, new NumberSeriesFill(ConfigRuntime::load($this->fillConfigDir, 'cs')));
    }

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $this->plan(), $this->connectors(), null, $this->fills());
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Snímek, předchozí kroky hotové (oblasti plněné ručně a zamčené),
     * období od roku 2023 a oblast Číselné řady otevřená a nerozhodnutá.
     */
    private function prepare(): void
    {
        $this->loadSnapshot();
        $areas = new AreaStore($this->db);
        foreach (self::EARLIER_AREAS as $area) {
            $areas->setMode($area, AreaMode::Manual, self::USER);
            $areas->setLocked($area, true, self::USER);
        }
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $this->openAreas(self::AREA);
        $this->refresher()->refresh($this->code);
    }

    private function mode(AreaMode $mode): void
    {
        $this->areaModes(null, $this->fills())->change(self::AREA, $mode, self::USER);
        $this->refresher()->refresh($this->code);
    }

    /** Rozhodne položku mapy jako formulář položky: akce a případně cíl. */
    private function decide(string $key, string $action, ?string $target = null): DocumentResult
    {
        $gateway = new TableGateway(
            MapStore::ENTRIES,
            $this->db->getDibiConnection(),
            $this->documents,
            null,
            $this->config,
            $this->dsConfig,
            tableDef: $this->tables[MapStore::ENTRIES],
        );
        return $gateway->saveDocument(
            ['id' => (int) $this->entries(self::AREA)[$key]['id'], 'action' => $action] + ($target === null ? [] : ['target_ref' => $target]),
        );
    }

    /** Rozhodnutí zapsané napřímo — to, co formulář položky nenabídne. */
    private function force(string $key, string $action): void
    {
        $this->store->updateEntry((int) $this->entries(self::AREA)[$key]['id'], ['state' => 'approved', 'action' => $action, 'target_ref' => null]);
    }

    private function approveProposals(): void
    {
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $map = $this->map(self::AREA);
        foreach ($this->entries(self::AREA) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            }
        }
    }

    private function skip(string $key): void
    {
        (new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors()))->skip($this->entries(self::AREA)[$key], self::USER);
    }

    private function state(): ?AreaState
    {
        return $this->converter()->status($this->source())->area(self::AREA)?->state;
    }

    private function stepState(): ?StepState
    {
        foreach ($this->converter()->status($this->source())->steps as $step) {
            if ($step->step->id === self::STEP) {
                return $step->state;
            }
        }
        return null;
    }

    private function convert(bool $dryRun = false): AreaConvertResult
    {
        return $this->converter()->convert($this->source(), self::AREA, $dryRun);
    }

    /** Řady zdroje rozhodnuté a převedené: N1–N3 založené, ostatní se nepřevádějí. */
    private function convertFromTheSource(): void
    {
        $this->prepare();
        $this->mode(AreaMode::Source);
        $this->approveProposals();
        $this->skip('N5');
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
    }

    /**
     * Řady testu v cíli: řada s původem pod klíčem ve zdroji bez prefixu
     * (`N1`), řada bez původu pod kódem bez prefixu se znakem `#` (`#fv`).
     *
     * @return array<string, array<string, mixed>>
     */
    private function series(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [id]', self::NUMBER_SERIES, $this->prefix . '%') as $row) {
            $key = $row['source_ref'] === null ? '#' . $row['code'] : (string) $row['source_ref'];
            $rows[str_replace($this->prefix, '', $key)] = $row;
        }
        ksort($rows);
        return $rows;
    }

    /**
     * Řady testu v cíli zkráceně: kód bez prefixu, typ dokladu bez prefixu,
     * kód v čísle, vzorec, restart, stav.
     *
     * @return array<string, list<mixed>>
     */
    private function seriesBrief(): array
    {
        return array_map(
            fn (array $row): array => [
                str_replace($this->prefix, '', (string) $row['code']),
                str_replace($this->prefix, '', (string) $row['doc_type']),
                $row['doc_number_code'],
                $row['doc_number_pattern'],
                $row['reset_scope'],
                (int) $row['docState'],
            ],
            $this->series(),
        );
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` bez prefixu testu */
    private function findingsOf(AreaConvertResult $result): array
    {
        return array_map(
            fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . str_replace($this->prefix, '', $finding->sourceKey),
            $result->findings,
        );
    }

    /** @return list<string> */
    private static function findings(AreaConvertResult $result): array
    {
        return array_map(static fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . $finding->sourceKey . ': ' . $finding->message, $result->findings);
    }

    // ── Ze zdroje ──────────────────────────────────────────────────────────

    public function testSeriesOfTheSourceAreProposedByTheirUseInThePeriod(): void
    {
        $this->prepare();
        // Krok se otevřel po Číselnících a Osobách.
        $this->assertSame(StepState::Undecided, $this->stepState());

        $this->mode(AreaMode::Source);

        // Použitá řada „založit“, nepoužitá „nepoužito“; řadu typu, který
        // Shipard nemá, konektor založit neumí — použitá zůstává k rozhodnutí.
        $this->assertSame(
            [
                'N1' => 'proposed/create/-/create',
                'N2' => 'proposed/create/-/create',
                'N3' => 'proposed/create/-/create',
                'N4' => 'proposed/skip/-/unused',
                'N5' => 'unmapped/-/-/-',
                'N6' => 'proposed/skip/-/unused',
            ],
            $this->decisions(self::AREA),
        );
        $entries = $this->entries(self::AREA);
        $this->assertSame(
            [null, 'Typ dokladu řady Nový Shipard nemá.'],
            [$entries['N5']['create_values'], $entries['N5']['create_blocked']],
        );
        // Použití řady = doklady, které ji nesou: v období a celkem.
        $this->assertSame(
            ['N1' => [2, 3], 'N2' => [1, 1], 'N3' => [1, 1], 'N4' => [0, 2], 'N5' => [1, 1], 'N6' => [0, 0]],
            array_map(static fn (array $entry): array => [(int) $entry['stats']['count'], (int) $entry['stats']['countTotal']], $entries),
        );
        $this->assertSame(AreaState::ToDecide, $this->state());
    }

    public function testSeriesFromTheSourceAreCreatedThroughTheirDocument(): void
    {
        $this->prepare();
        $this->mode(AreaMode::Source);
        $this->approveProposals();
        // Blokovaná použitá řada drží oblast, dokud se nerozhodne „nepřevádět“.
        $this->assertSame(AreaState::ToDecide, $this->state());
        $this->skip('N5');
        $this->assertSame(AreaState::ToConvert, $this->state());

        $plan = $this->convert(dryRun: true);
        $this->assertSame([3, []], [$plan->count(AreaDiffGroup::Create), self::findings($plan)]);
        $this->assertSame([], $this->series(), 'suchý běh nic nezapsal');

        $result = $this->convert();

        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([3, 0], [$result->count(AreaDiffGroup::Create), $result->standardRows]);
        // Kód, typ, kód v čísle, vzorec i restart jsou z hodnot konektoru; stav V pořádku.
        $this->assertSame(
            [
                'N1' => ['fv', 'invno', null, '%D%y%4', 'fiscal_year', 40],
                'N2' => ['fv-2', 'invno', '2', '%D%y%C%4', 'fiscal_year', 40],
                'N3' => ['fp', 'invni', null, '%D%y%4', 'fiscal_year', 40],
            ],
            $this->seriesBrief(),
        );
        foreach ($this->series() as $key => $row) {
            $this->assertSame([self::KIND, $this->prefix . $key], [$row['source_kind'], $row['source_ref']]);
            $this->assertSame(3, (int) $row['docStateMain']);
        }
        $this->assertSame('Faktury vydané', $this->series()['N1']['name']);
        $this->assertSame(AreaState::Ready, $this->state());

        // Druhý běh nic nezapíše.
        $again = $this->convert();
        $this->assertSame([0, 0, true], [$again->operations(), $again->standardRows, $again->isClean()]);

        (new AreaStore($this->db))->setLocked(self::AREA, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state());
    }

    public function testBlockedSeriesIsNotCreated(): void
    {
        $this->prepare();
        $this->mode(AreaMode::Source);
        $this->approveProposals();
        // „Založit“ zapsané napřímo — formulář ho blokované hodnotě nenabídne.
        $this->force('N5', 'create');

        $result = $this->convert();

        $this->assertSame(['blocked N5'], $this->findingsOf($result));
        $this->assertStringContainsString('Typ dokladu řady Nový Shipard nemá.', self::findings($result)[0]);
        $this->assertSame(['N1', 'N2', 'N3'], array_keys($this->series()));
        $this->assertNotSame(AreaState::Ready, $this->state());

        // S „nepřevádět“ je oblast vyrovnaná; nepoužitá blokovaná řada ji nedrží vůbec.
        $this->skip('N5');
        $this->assertSame(AreaState::Ready, $this->state());
    }

    // ── Výchozí Shipardu ───────────────────────────────────────────────────

    public function testDefaultSeriesOfShipardGetTheSeriesOfTheSourceMappedOnThem(): void
    {
        $this->prepare();
        $this->mode(AreaMode::Standard);
        // Cíl tu staví výchozí data — „založit“ se nenavrhuje (D91) a výchozí řady ještě nejsou.
        $this->assertSame(
            [
                'N1' => 'unmapped/-/-/-',
                'N2' => 'unmapped/-/-/-',
                'N3' => 'unmapped/-/-/-',
                'N4' => 'proposed/skip/-/unused',
                'N5' => 'unmapped/-/-/-',
                'N6' => 'proposed/skip/-/unused',
            ],
            $this->decisions(self::AREA),
        );

        $plan = $this->convert(dryRun: true);
        $this->assertSame(2, $plan->standardRows);
        $this->assertSame([], $this->series(), 'suchý běh nic nezapsal');
        $this->assertTrue($this->convert()->written);

        // Výchozí řada každého nevázaného typu: kód je typ dokladu, bez
        // původu — patří lidem (D71). Typ vázaný na pokladnu řadu nedostal.
        $this->assertSame(
            [
                '#fp' => ['fp', 'fp', null, '%D%y%4', 'fiscal_year', 40],
                '#fv' => ['fv', 'fv', null, '%D%y%4', 'fiscal_year', 40],
            ],
            $this->seriesBrief(),
        );
        $this->assertSame([null, null], array_values(array_column($this->series(), 'source_kind')));

        // Po doplnění se mapa obnovila: řada s kódem výchozí řady má návrh
        // „stejný kód“, ostatní použité jsou k rozhodnutí.
        $this->assertSame(
            [
                'N1' => 'proposed/map/@fv/sameCode',
                'N2' => 'unmapped/-/-/-',
                'N3' => 'proposed/map/@fp/sameCode',
                'N4' => 'proposed/skip/-/unused',
                'N5' => 'unmapped/-/-/-',
                'N6' => 'proposed/skip/-/unused',
            ],
            $this->decisions(self::AREA),
        );
        $this->assertSame(AreaState::ToDecide, $this->state());
        $this->approveProposals();

        // Druhá řada faktur zmapovaná na výchozí řadu, řada cizího typu se nepřevádí.
        $mapped = $this->decide('N2', 'map', '@' . $this->prefix . 'fv');
        $this->assertTrue($mapped->isSuccess(), (string) $mapped->getErrorMessage());
        $this->skip('N5');
        $this->assertSame(AreaState::Ready, $this->state());
        $nothing = $this->convert();
        $this->assertSame([0, 0, true], [$nothing->operations(), $nothing->standardRows, $nothing->isClean()]);

        // Nebo založená navíc (D91) — s kódem z hodnot konektoru a původem.
        $created = $this->decide('N2', 'create');
        $this->assertTrue($created->isSuccess(), (string) $created->getErrorMessage());
        $this->assertSame(AreaState::ToConvert, $this->state());
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([1, 0], [$result->count(AreaDiffGroup::Create), $result->standardRows]);
        $own = $this->series()['N2'];
        $this->assertSame(
            [$this->prefix . 'fv-2', 'invno', '2', self::KIND, $this->prefix . 'N2', 40],
            [$own['code'], $own['doc_type'], $own['doc_number_code'], $own['source_kind'], $own['source_ref'], (int) $own['docState']],
        );
        $status = $this->converter()->status($this->source())->area(self::AREA);
        $this->assertSame([AreaState::Ready, 0], [$status?->state, $status?->lineageRows], 'řádek schváleného „založit“ nejsou data z jiného způsobu');

        // Druhý běh nic nezapíše.
        $again = $this->convert();
        $this->assertSame([0, 0, true], [$again->operations(), $again->standardRows, $again->isClean()]);
    }

    /** „Založit“ na kód výchozí řady je konflikt — výchozí řada zůstává. */
    public function testCreateOnTheCodeOfADefaultSeriesIsAConflict(): void
    {
        $this->prepare();
        $this->mode(AreaMode::Standard);
        $this->convert();
        // Rozhodnutí zapsané napřímo — formulář „založit“ na klíč výchozích dat nenabídne.
        $this->force('N1', 'create');

        $result = $this->convert();

        $this->assertSame(['conflict N1'], $this->findingsOf($result));
        $default = $this->series()['#fv'];
        $this->assertSame([null, 'Faktura testu'], [$default['source_kind'], $default['name']]);
    }

    // ── Přestavět z rozhodnutí ────────────────────────────────────────────────────────

    /** Po resetu cíle postaví Převést vše řady znovu z rozhodnutí. */
    public function testConvertAllRebuildsTheSeriesAfterTheReset(): void
    {
        $this->convertFromTheSource();
        (new AreaStore($this->db))->setLocked(self::AREA, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state());
        $before = $this->seriesBrief();
        $this->assertCount(3, $before);

        // Reset zdroje dat: řady jsou pryč; rozhodnutí, způsob a zámek zůstávají.
        $this->db->deleteWhere(self::NUMBER_SERIES, '[code] LIKE %s', $this->prefix . '%');
        $this->assertSame(AreaState::LockedToConvert, $this->state());

        $results = $this->converter()->convertAll($this->source());

        $byArea = [];
        foreach ($results as $result) {
            $byArea[$result->area->id] = [$result->written, $result->isClean(), $result->standardRows, $result->count(AreaDiffGroup::Create)];
        }
        $this->assertSame([true, true, 0, 3], $byArea[self::AREA] ?? null);
        $this->assertSame($before, $this->seriesBrief());
        $this->assertSame(AreaState::Done, $this->state());
    }

    // ── Konec režimu převodu ───────────────────────────────────────────────

    /**
     * Konec režimu převodu (#185 D110, tasks/import-docs-prep.md U5):
     * `ds-upgrade` pak pouští provisioner řad — vedle řad převedených ze
     * zdroje vznikne výchozí řada jen typu dokladu, který žádnou řadu nemá,
     * a nic se nezdvojí.
     *
     * Sdílený zdroj dat testů má řadu každého typu. Čistý zdroj dat převodu
     * tu proto vzniká uvnitř transakce, která se vždy vrátí.
     */
    public function testEndOfConversionAddsASeriesOnlyToTheTypeWithoutOne(): void
    {
        $this->convertFromTheSource();
        // Ze zdroje: dvě řady faktur vydaných a jedna řada faktur přijatých.
        $this->assertSame(
            ['N1' => 'invno', 'N2' => 'invno', 'N3' => 'invni'],
            array_map(static fn (array $row): string => (string) $row['doc_type'], $this->series()),
        );
        $before = (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n', self::NUMBER_SERIES);

        $this->db->begin();
        try {
            $this->db->deleteWhere(self::NUMBER_SERIES, '[code] IS NULL OR [code] NOT LIKE %s', $this->prefix . '%');
            // Provisioner jako v `ds-upgrade` — nad typy dokladů zdroje dat.
            $provisioner = new NumberSeriesProvisioner($this->db, $this->config);
            // Výchozí řada typu má kód typu dokladu: chybí všem nevázaným typům kromě faktur vydaných a přijatých.
            $unbound = $provisioner->codes();
            $missing = array_values(array_diff($unbound, ['invno', 'invni']));
            $this->assertContains('invno', $unbound);
            $this->assertContains('invni', $unbound);
            $this->assertNotSame([], $missing, 'zdroj dat má i typy dokladů, kterým zdroj řadu nedal');

            $this->assertSame($missing, $provisioner->plan());
            $this->assertSame(
                ['created' => count($missing), 'existing' => 2],
                $provisioner->provision()['numberSeries'],
            );
            $this->assertSame([], $provisioner->plan(), 'druhý běh nic');
            $this->assertSame(['created' => 0, 'existing' => count($unbound)], $provisioner->provision()['numberSeries']);

            // Nic se nezdvojilo: typy s řadou ze zdroje mají jen ty své, ostatní po jedné výchozí bez původu.
            $byType = [];
            foreach ($this->db->fetchAll('SELECT [doc_type], [code], [source_kind], [docState] FROM %n ORDER BY [id]', self::NUMBER_SERIES) as $row) {
                $byType[(string) $row['doc_type']][] = [(string) $row['code'], $row['source_kind'], (int) $row['docState']];
            }
            $expected = [
                'invno' => [[$this->prefix . 'fv', self::KIND, 40], [$this->prefix . 'fv-2', self::KIND, 40]],
                'invni' => [[$this->prefix . 'fp', self::KIND, 40]],
            ];
            foreach ($missing as $docType) {
                $expected[$docType] = [[$docType, null, 40]];
            }
            ksort($expected);
            ksort($byType);
            $this->assertSame($expected, $byType);
        } finally {
            $this->db->rollback();
        }
        $this->assertSame($before, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n', self::NUMBER_SERIES), 'transakce se vrátila');
    }
}
