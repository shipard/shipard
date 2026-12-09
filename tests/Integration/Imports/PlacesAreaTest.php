<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Base\Places\PlaceTypes;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Standard\PlaceKindsFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\LineageDetailExtension;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Krok **Místa** (#185 D121–D123, tasks/import-places.md U2–U4): Druhy míst
 * jako výchozí data Shipardu a Místa ze zdroje — první oblast se stromem.
 * Nadřazené místo je položka téže mapy, takže jeden Převést staví strom od
 * kořene a archivuje od listů.
 *
 * Sdílený zdroj dat testů seedové druhy míst má — plnič i dokument místa
 * proto běží nad vlastními typy testu (`<prefix>b` budova, `<prefix>f`
 * podlaží, `<prefix>r` místnost) v kopii zkompilované konfigurace; skutečné
 * typy kryjí unit testy provisioneru a plniče.
 */
class PlacesAreaTest extends ImportMapsTestCase
{
    private const AREA = self::AREA_PLACES;
    private const KINDS = self::AREA_PLACE_KINDS;
    private const FY = 'fiscalYears';
    private const KIND = 'import.testSystem';
    private const USER = 7;

    private ConfigRuntime $config;
    private DocumentRegistry $documents;
    private ?StandardFills $standardFills = null;
    private ?string $configDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::PLACE_KINDS, self::PLACES] as $table) {
            if (!isset($this->tables[$table])) {
                $this->markTestSkipped("Zdroj dat nemá tabulku {$table}.");
            }
        }
        $this->config = $this->configWithOwnTypes();
        if (ConversionPlan::fromConfig($this->config)->area(self::AREA) === null) {
            $this->markTestSkipped('Plán převodu nemá krok Místa — spusť ds-upgrade.');
        }
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    protected function onTearDown(): void
    {
        if ($this->configDir !== null) {
            @unlink($this->configDir . '/config/configuration/compiled.cs.json');
            @rmdir($this->configDir . '/config/configuration');
            @rmdir($this->configDir . '/config');
            @rmdir($this->configDir);
        }
        parent::onTearDown();
    }

    // ── fixture ─────────────────────────────────────────────────────────────

    /**
     * Zkompilovaná konfigurace zdroje dat s typy míst testu místo
     * skutečných: úrovně jako budova › podlaží › místnost, bez adresy.
     */
    private function configWithOwnTypes(): ConfigRuntime
    {
        $compiled = json_decode(
            (string) file_get_contents($this->realDsPath . '/config/configuration/compiled.cs.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $compiled['items'][PlaceTypes::CFG_ITEM] = [
            $this->prefix . 'b' => ['name' => 'Budova testu', 'level' => 20, 'order' => 10],
            $this->prefix . 'f' => ['name' => 'Podlaží testu', 'level' => 30, 'order' => 20],
            $this->prefix . 'r' => ['name' => 'Místnost testu', 'level' => 40, 'order' => 30],
        ];
        // Konektor testu — dokument položky si z konfigurace bere definici mapy (D127).
        $compiled['items'][ImportConnectors::CFG_ITEM] = [TestSystemConnector::KIND => ['class' => TestSystemConnector::class]]
            + (array) ($compiled['items'][ImportConnectors::CFG_ITEM] ?? []);
        $this->configDir = sys_get_temp_dir() . '/shpd_places_' . $this->prefix;
        mkdir($this->configDir . '/config/configuration', 0755, true);
        file_put_contents($this->configDir . '/config/configuration/compiled.cs.json', (string) json_encode($compiled));
        return ConfigRuntime::load($this->configDir, 'cs');
    }

    /** Plnič druhů míst nad typy testu. */
    private function fills(): StandardFills
    {
        return $this->standardFills ??= StandardFills::default()
            ->with(StandardFills::PLACE_KINDS, new PlaceKindsFill($this->config));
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
     * Snímek, hotové Úvodní nastavení (fiskální roky ručně), období od roku
     * 2023 a krok Místa otevřený a nerozhodnutý. Účetní rozvrh hotový není
     * — krok Místa na něj nečeká.
     *
     * @param array<string, string> $replace náhrady ve fixtuře snímku
     */
    private function prepare(array $replace = []): void
    {
        $this->loadSnapshot('converter.sql', $replace);
        $this->areaModes(null, $this->fills())->change(self::FY, AreaMode::Manual, self::USER);
        (new AreaStore($this->db))->setLocked(self::FY, true, self::USER);
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $this->openAreas(self::KINDS, self::AREA);
        $this->refresher()->refresh($this->code);
    }

    private function mode(string $areaId, AreaMode $mode): void
    {
        $this->areaModes(null, $this->fills())->change($areaId, $mode, self::USER);
        $this->refresher()->refresh($this->code);
    }

    /** Rozhodne položku mapy jako formulář položky. */
    private function decide(string $key, string $action): DocumentResult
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
        $saved = $gateway->saveDocument(['id' => (int) $this->entries(self::AREA)[$key]['id'], 'action' => $action]);
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        return $saved;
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

    private function state(string $areaId = self::AREA): ?AreaState
    {
        return $this->converter()->status($this->source())->area($areaId)?->state;
    }

    private function stepState(): ?StepState
    {
        foreach ($this->converter()->status($this->source())->steps as $step) {
            if ($step->step->id === 'places') {
                return $step->state;
            }
        }
        return null;
    }

    private function convert(string $areaId = self::AREA, bool $dryRun = false): AreaConvertResult
    {
        return $this->converter()->convert($this->source(), $areaId, $dryRun);
    }

    /** Druhy míst výchozími daty a převedené. */
    private function convertKinds(): void
    {
        $this->mode(self::KINDS, AreaMode::Standard);
        $result = $this->convert(self::KINDS);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
    }

    /**
     * Celý krok až po rozhodnutá místa: druhy převedené, místa ze zdroje
     * s návrhy schválenými.
     *
     * @param array<string, string> $replace náhrady ve fixtuře snímku
     */
    private function prepareTree(array $replace = []): void
    {
        $this->prepare($replace);
        $this->convertKinds();
        $this->mode(self::AREA, AreaMode::Source);
        $this->approveProposals();
    }

    /** Krok až po převedený strom. */
    private function convertedTree(): void
    {
        $this->prepareTree();
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
    }

    /**
     * Druhy míst testu v cíli podle typu bez prefixu (`b`, `f`, `r`).
     *
     * @return array<string, array<string, mixed>>
     */
    private function kinds(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [system_code] LIKE %s ORDER BY [system_code]', self::PLACE_KINDS, $this->prefix . '%') as $row) {
            $rows[str_replace($this->prefix, '', (string) $row['system_code'])] = $row;
        }
        return $rows;
    }

    /**
     * Místa testu v cíli podle klíče ve zdroji bez prefixu (řádek bez původu `#id`).
     *
     * @return array<string, array<string, mixed>>
     */
    private function places(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [id]', self::PLACES, $this->prefix . '%') as $row) {
            $rows[$row['source_ref'] === null ? '#' . $row['id'] : str_replace($this->prefix, '', (string) $row['source_ref'])] = $row;
        }
        ksort($rows);
        return $rows;
    }

    /**
     * Strom v cíli zkráceně: klíč → `[klíč nadřazeného, pořadí mezi sourozenci, stav]`.
     *
     * @return array<string, array{0: ?string, 1: int, 2: int}>
     */
    private function tree(): array
    {
        $places = $this->places();
        $keys = [];
        foreach ($places as $key => $row) {
            $keys[(int) $row['id']] = $key;
        }
        return array_map(
            static fn (array $row): array => [
                $row['parent'] === null ? null : ($keys[(int) $row['parent']] ?? '?'),
                (int) $row['order_pos'],
                (int) $row['docState'],
            ],
            $places,
        );
    }

    /**
     * Nevyřešené odkazy plánu oblasti Místa: klíč místa bez prefixu →
     * sloupec → důvod.
     *
     * @return array<string, array<string, string>>
     */
    private function unresolved(): array
    {
        $out = [];
        $diff = $this->converter()->status($this->source())->area(self::AREA)?->diff;
        foreach ($diff?->items(AreaDiffGroup::Unresolved) ?? [] as $item) {
            foreach ($item->unresolved as $reference) {
                $out[str_replace($this->prefix, '', $item->sourceKey)][$reference->column] = $reference->reason;
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult $result): array
    {
        return array_filter($result->counts);
    }

    /** @return list<string> nálezy zkráceně a seřazené: `druh klíč` bez prefixu testu */
    private function findingsOf(AreaConvertResult $result): array
    {
        $findings = array_map(
            fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . str_replace($this->prefix, '', $finding->sourceKey),
            $result->findings,
        );
        sort($findings);
        return $findings;
    }

    /** @return list<string> */
    private static function findings(AreaConvertResult $result): array
    {
        return array_map(static fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . $finding->sourceKey . ': ' . $finding->message, $result->findings);
    }

    private function message(AreaConvertResult $result, string $key): string
    {
        foreach ($result->findings as $finding) {
            if ($finding->sourceKey === $this->prefix . $key) {
                return $finding->message;
            }
        }
        return '';
    }

    // ── Druhy míst ─────────────────────────────────────────────────────────

    public function testPlaceKindsAreFilledWithTheDefaultsOfShipard(): void
    {
        $this->prepare();
        // Krok Místa se otevřel po Úvodním nastavení; na Účetní rozvrh nečeká.
        $this->assertSame(StepState::Undecided, $this->stepState());

        // Druhy míst zdroj převodu neplní — „ze zdroje“ oblast neumí.
        try {
            $this->areaModes(null, $this->fills())->change(self::KINDS, AreaMode::Source, self::USER);
            $this->fail('Oblast Druhy míst nemá jít plnit ze zdroje.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NOT_FROM_SOURCE, $e->rule);
        }

        $this->mode(self::KINDS, AreaMode::Standard);
        $this->assertSame(AreaState::ToConvert, $this->state(self::KINDS));
        $plan = $this->convert(self::KINDS, dryRun: true);
        $this->assertSame([3, []], [$plan->standardRows, self::findings($plan)]);
        $this->assertSame([], $this->kinds(), 'suchý běh nic nezapsal');

        $result = $this->convert(self::KINDS);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(3, $result->standardRows);
        // Jeden druh na typ: název a typ z typu, systémový kód = id typu, V pořádku.
        $this->assertSame(
            ['b' => ['Budova testu', $this->prefix . 'b', 40], 'f' => ['Podlaží testu', $this->prefix . 'f', 40], 'r' => ['Místnost testu', $this->prefix . 'r', 40]],
            array_map(static fn (array $row): array => [$row['name'], $row['type'], (int) $row['docState']], $this->kinds()),
        );
        $this->assertSame(AreaState::Ready, $this->state(self::KINDS));

        // Seed je — druhý běh nic nezapíše a oblast zůstává vyrovnaná.
        $again = $this->convert(self::KINDS);
        $this->assertSame([0, 0, true], [$again->operations(), $again->standardRows, $again->isClean()]);

        // Hotovo; smazaný seedový druh Převést doplní.
        (new AreaStore($this->db))->setLocked(self::KINDS, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state(self::KINDS));
        $this->db->deleteWhere(self::PLACE_KINDS, '[id] = %i', (int) $this->kinds()['f']['id']);
        $this->assertSame(AreaState::LockedToConvert, $this->state(self::KINDS));
        $this->assertSame(1, $this->convert(self::KINDS)->standardRows);
        $this->assertSame(['b', 'f', 'r'], array_keys($this->kinds()));
        $this->assertSame(AreaState::Done, $this->state(self::KINDS));
    }

    // ── Místa ──────────────────────────────────────────────────────────────

    public function testPlacesOfTheSourceAreProposedWithTheirKindAndParentAsReferences(): void
    {
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Source);

        // Živé místo „založit“, místo v archivu zdroje „nepoužito“; kandidát „stejný kód“ není.
        $create = 'proposed/create/-/create';
        $this->assertSame(
            ['B' => $create, 'C' => $create, 'C1' => $create, 'F1' => $create, 'F2' => $create, 'R10' => $create, 'R20' => $create, 'R9' => $create, 'X' => 'proposed/skip/-/unused'],
            $this->decisions(self::AREA),
        );
        $entries = $this->entries(self::AREA);
        // Druh odkazem na systémový kód, nadřazené místo odkazem na položku téže mapy; kořen nadřazené nemá.
        $this->assertSame(
            [
                'code' => $this->prefix . 'R9',
                'name' => 'Místnost 9',
                'kind' => ['ref' => '@system_code:' . $this->prefix . 'r'],
                'parent' => ['map' => 'places', 'key' => $this->prefix . 'F1'],
            ],
            $entries['R9']['create_values'],
        );
        $this->assertArrayNotHasKey('parent', $entries['B']['create_values']);
    }

    public function testOneConversionBuildsTheTreeFromTheRoot(): void
    {
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Source);
        $this->approveProposals();

        // Druhy míst v cíli nejsou — kořeny nemají druh a podstrom pod nimi nevznikne.
        $unresolved = $this->unresolved();
        $this->assertSame(['B', 'C', 'C1', 'F1', 'F2', 'R10', 'R20', 'R9'], array_keys($unresolved));
        $this->assertSame(['kind' => UnresolvedReference::NOT_FOUND], $unresolved['B']);
        $this->assertSame(UnresolvedReference::NOT_FOUND, $unresolved['R9']['kind']);
        $result = $this->convert();
        $this->assertSame(['unresolved' => 8], self::counts($result));
        $this->assertSame([], $this->places());

        $this->convertKinds();
        $this->assertSame([], $this->unresolved());
        $plan = $this->convert(dryRun: true);
        $this->assertSame([['create' => 8], true], [self::counts($plan), $plan->isClean()]);
        $this->assertSame([], $this->places(), 'suchý běh nic nezapsal');

        // Jeden Převést: nadřazené před podřízenými, sourozenci v přirozeném pořadí klíče (R9 před R10).
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(['create' => 8], self::counts($result));

        $tree = $this->tree();
        $top = $tree['B'][1];
        $this->assertSame(
            [
                'B' => [null, $top, 40],
                'C' => [null, $top + 1, 40],
                'C1' => ['C', 1, 40],
                'F1' => ['B', 1, 40],
                'F2' => ['B', 2, 40],
                'R10' => ['F1', 2, 40],
                'R20' => ['F2', 1, 40],
                'R9' => ['F1', 1, 40],
            ],
            $tree,
        );
        // Druh podle systémového kódu, kód a název ze zdroje, původ záznamu.
        $kinds = $this->kinds();
        $this->assertSame(
            ['B' => 'b', 'C' => 'b', 'C1' => 'f', 'F1' => 'f', 'F2' => 'f', 'R10' => 'r', 'R20' => 'r', 'R9' => 'r'],
            array_map(
                static fn (array $row): string => (string) array_search((int) $row['kind'], array_map(static fn (array $kind): int => (int) $kind['id'], $kinds), true),
                $this->places(),
            ),
        );
        $room = $this->places()['R9'];
        $this->assertSame(
            [$this->prefix . 'R9', 'Místnost 9', self::KIND, $this->prefix . 'R9'],
            [$room['code'], $room['name'], $room['source_kind'], $room['source_ref']],
        );
        $this->assertSame(AreaState::Ready, $this->state());

        // Detail místa: štítek „Převzato převodem“ a záložka Převod.
        $extension = new LineageDetailExtension();
        $context = new ModuleExtensionContext(self::PLACES, $this->db, $this->config, $this->dsConfig, 'cs', $this->tables[self::PLACES]);
        $this->assertCount(1, $extension->badges(self::PLACES, $room, $context));
        $tabs = $extension->tabs(self::PLACES, $room, $context);
        $this->assertSame([LineageDetailExtension::TAB_ID], array_column($tabs, 'id'));

        // Druhý běh nic nezapíše.
        $before = $this->places();
        $again = $this->convert();
        $this->assertSame([0, true, ['unchanged' => 8]], [$again->operations(), $again->isClean(), self::counts($again)]);
        $this->assertEquals($before, $this->places());

        // Krok je hotový, až jsou hotové obě oblasti.
        $locks = new AreaLocks($this->db, $this->plan());
        foreach ([self::KINDS, self::AREA] as $area) {
            $this->assertNotSame(StepState::Done, $this->stepState());
            $locks->lock($this->converter()->status($this->source()), $area, self::USER);
        }
        $this->assertSame(StepState::Done, $this->stepState());
    }

    /** Druhý snímek: nové podlaží a místnost přestěhovaná pod něj — v jednom běhu. */
    public function testPlaceMovesUnderTheParentCreatedInTheSameRun(): void
    {
        $this->convertedTree();
        $id = (int) $this->places()['R9']['id'];

        $this->loadSnapshot('converter-next.sql');
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::AREA)['F3']);
        $this->approveProposals();
        $this->assertSame(AreaState::ToConvert, $this->state());
        $plan = $this->convert(dryRun: true);
        $this->assertSame(['create' => 1, 'update' => 1, 'unchanged' => 7], self::counts($plan));

        $result = $this->convert();

        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $tree = $this->tree();
        // Nové podlaží na konec sourozenců, místnost pod něj — a týž řádek, ne nový.
        $this->assertSame([['B', 3, 40], ['F3', 1, 40], ['F1', 2, 40]], [$tree['F3'], $tree['R9'], $tree['R10']]);
        $this->assertSame($id, (int) $this->places()['R9']['id']);
        $this->assertSame(AreaState::Ready, $this->state());
        $this->assertSame(0, $this->convert()->operations());
    }

    /** Nadřazené místo „nepřevádět“ před prvním Převést: podstrom nevznikne, zbytek stromu ano. */
    public function testSubtreeOfAPlaceThatIsNotConvertedIsNotCreated(): void
    {
        $this->prepareTree();
        $this->decide('B', 'skip');

        // Přímo podřízená místa odkazují na položku, která se nepřevádí; místa pod nimi na místo, které nevznikne.
        $notConverted = ['parent' => UnresolvedReference::NOT_CONVERTED];
        $notCreated = ['parent' => UnresolvedReference::PARENT_NOT_CREATED];
        $this->assertSame(
            ['F1' => $notConverted, 'F2' => $notConverted, 'R10' => $notCreated, 'R20' => $notCreated, 'R9' => $notCreated],
            $this->unresolved(),
        );

        $result = $this->convert();

        $this->assertTrue($result->written);
        $this->assertSame(['create' => 2, 'unresolved' => 5], self::counts($result));
        $this->assertSame(['unresolved F1', 'unresolved F2', 'unresolved R10', 'unresolved R20', 'unresolved R9'], $this->findingsOf($result));
        $this->assertSame(
            'Záznam nejde zapsat — Nadřazené místo: nadřazený záznam ' . $this->prefix . 'F1 — 1. podlaží v tomto převodu nevznikne.',
            $this->message($result, 'R9'),
        );
        $this->assertSame(['C' => null, 'C1' => 'C'], array_map(static fn (array $row): ?string => $row[0], $this->tree()));
        $this->assertSame(AreaState::ToConvert, $this->state());
        try {
            (new AreaLocks($this->db, $this->plan()))->lock($this->converter()->status($this->source()), self::AREA, self::USER);
            $this->fail('Oblast s nevyřešeným odkazem nemá jít označit za hotovou.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NOT_READY, $e->rule);
        }

        // Rozhodnutí nadřazeného místa nález vyřeší celým podstromem.
        $this->decide('B', 'create');
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(['create' => 6, 'unchanged' => 2], self::counts($result));
        $this->assertSame(['B', 'C', 'C1', 'F1', 'F2', 'R10', 'R20', 'R9'], array_keys($this->places()));
        $this->assertSame(AreaState::Ready, $this->state());
    }

    /** Podstrom „nepřevádět“ po převodu se archivuje od listů a „založit“ ho obnoví od kořene. */
    public function testSubtreeIsArchivedFromTheLeavesAndRestoredFromTheRoot(): void
    {
        $this->convertedTree();
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $this->places());

        foreach (['F1', 'R9', 'R10'] as $key) {
            $this->decide($key, 'skip');
        }
        $plan = $this->convert(dryRun: true);
        $this->assertSame([['archive' => 3, 'unchanged' => 5], true], [self::counts($plan), $plan->isClean()]);

        $result = $this->convert();

        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $tree = $this->tree();
        // Archiv místo ve stromu nechává: nadřazené místo i pořadí zůstávají.
        $this->assertSame([['B', 1, 70], ['F1', 1, 70], ['F1', 2, 70], ['B', 2, 40]], [$tree['F1'], $tree['R9'], $tree['R10'], $tree['F2']]);
        $this->assertSame(AreaState::Ready, $this->state());
        $this->assertSame(0, $this->convert()->operations());

        foreach (['F1', 'R9', 'R10'] as $key) {
            $this->decide($key, 'create');
        }
        $plan = $this->convert(dryRun: true);
        $this->assertSame(['restore' => 3, 'unchanged' => 5], self::counts($plan));

        $result = $this->convert();

        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $tree = $this->tree();
        $this->assertSame([['B', 1, 40], ['F1', 1, 40], ['F1', 2, 40]], [$tree['F1'], $tree['R9'], $tree['R10']]);
        $this->assertSame($ids, array_map(static fn (array $row): int => (int) $row['id'], $this->places()), 'obnova vrací tytéž řádky');
        $this->assertSame(0, $this->convert()->operations());
    }

    /**
     * Co plán nepředvídá a odmítne až dokument místa: nadřazené místo
     * „nepřevádět“, když jeho podřízená zůstávají „založit“. Převod oblasti
     * se vrátí celý — vyřeší to rozhodnutí celého podstromu.
     */
    public function testArchivingAParentWhoseChildrenStayIsRefusedByTheDocument(): void
    {
        $this->convertedTree();
        $this->decide('F1', 'skip');

        // Podřízená místa odkazují na položku, která se nepřevádí — zůstávají, jak jsou.
        $notConverted = ['parent' => UnresolvedReference::NOT_CONVERTED];
        $this->assertSame(['R10' => $notConverted, 'R9' => $notConverted], $this->unresolved());

        $result = $this->convert();

        $this->assertFalse($result->written, 'převod oblasti se vrátil');
        $this->assertSame(['failed F1', 'unresolved R10', 'unresolved R9'], $this->findingsOf($result));
        $this->assertStringContainsString('podřízená místa', $this->message($result, 'F1'));
        $this->assertSame([['B', 1, 40], ['F1', 1, 40]], [$this->tree()['F1'], $this->tree()['R9']]);

        // Rozhodnutý celý podstrom jde archivovat.
        $this->decide('R9', 'skip');
        $this->decide('R10', 'skip');
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([70, 70, 70], [$this->tree()['F1'][2], $this->tree()['R9'][2], $this->tree()['R10'][2]]);
    }

    /** Cyklus v hodnotách zdroje je nález u míst cyklu; místa pod nimi nevzniknou, zbytek stromu ano. */
    public function testCycleInTheSourceIsAFinding(): void
    {
        // Budova A je ve zdroji pod místností 9 — a ta přes 1. podlaží pod budovou A.
        $this->prepareTree(["(1,'{p}B','{p}B','Budova A','{p}b',NULL,0)" => "(1,'{$this->prefix}B','{$this->prefix}B','Budova A','{$this->prefix}b',5,0)"]);

        $cycle = ['parent' => UnresolvedReference::CYCLE];
        $notCreated = ['parent' => UnresolvedReference::PARENT_NOT_CREATED];
        $this->assertSame(
            ['B' => $cycle, 'F1' => $cycle, 'F2' => $notCreated, 'R10' => $notCreated, 'R20' => $notCreated, 'R9' => $cycle],
            $this->unresolved(),
        );

        $result = $this->convert();

        $this->assertSame(['create' => 2, 'unresolved' => 6], self::counts($result));
        $this->assertSame(
            'Záznam nejde zapsat — Nadřazené místo: nadřazený záznam ' . $this->prefix . 'R9 — Místnost 9 vede zpět k tomuto záznamu — strom má cyklus.',
            $this->message($result, 'B'),
        );
        $this->assertSame(['C', 'C1'], array_keys($this->places()));
        $this->assertSame(AreaState::ToConvert, $this->state());
    }

    /** Kód místa je klíč celé tabulky (D122): druhé místo se stejným kódem je konflikt, i pod jiným nadřazeným. */
    public function testSecondPlaceWithTheSameCodeIsAConflict(): void
    {
        // Místnost 20 ve 2. podlaží má ve zdroji kód místnosti 10 z 1. podlaží.
        $this->prepareTree(["(6,'{p}R20','{p}R20'," => "(6,'{$this->prefix}R20','{$this->prefix}R10',"]);

        $plan = $this->convert(dryRun: true);
        $this->assertSame(['create' => 7, 'conflict' => 1], self::counts($plan));
        $result = $this->convert();

        $this->assertSame(['conflict R20'], $this->findingsOf($result));
        $status = $this->converter()->status($this->source())->area(self::AREA);
        $this->assertSame(
            [AreaDiffItem::REASON_KEY_TAKEN],
            array_map(static fn (AreaDiffItem $item): ?string => $item->reason, $status?->diff?->items(AreaDiffGroup::Conflict) ?? []),
        );
        $this->assertSame(['B', 'C', 'C1', 'F1', 'F2', 'R10', 'R9'], array_keys($this->places()));
        $this->assertSame(AreaState::ToConvert, $this->state());
    }

    // ── Přestavět z rozhodnutí ────────────────────────────────────────────────────────

    /** Po resetu cíle postaví Převést vše druhy míst i celý strom znovu z rozhodnutí. */
    public function testConvertAllRebuildsTheKindsAndTheTreeAfterTheReset(): void
    {
        $this->convertedTree();
        $areas = new AreaStore($this->db);
        foreach ([self::KINDS, self::AREA] as $area) {
            $areas->setLocked($area, true, self::USER);
        }
        $this->assertSame(StepState::Done, $this->stepState());
        $built = fn (): array => [
            array_keys($this->kinds()),
            array_map(static fn (array $row): array => [$row[0], $row[2]], $this->tree()),
        ];
        $before = $built();
        $this->assertSame(['b', 'f', 'r'], $before[0]);
        $this->assertCount(8, $before[1]);

        // Reset zdroje dat: místa i druhy jsou pryč; rozhodnutí, způsoby a zámky zůstávají.
        foreach ([self::PLACES => 'code', self::PLACE_KINDS => 'system_code'] as $table => $column) {
            $this->db->deleteWhere($table, '%n LIKE %s', $column, $this->prefix . '%');
        }
        $this->assertSame(StepState::LockedToConvert, $this->stepState());

        $results = $this->converter()->convertAll($this->source());

        $byArea = [];
        foreach ($results as $result) {
            $byArea[$result->area->id] = [$result->written, $result->isClean(), $result->standardRows, $result->count(AreaDiffGroup::Create)];
        }
        $this->assertSame(
            [self::KINDS => [true, true, 3, 0], self::AREA => [true, true, 0, 8]],
            array_intersect_key($byArea, [self::KINDS => 1, self::AREA => 1]),
        );
        $this->assertSame($before, $built());
        $this->assertSame(StepState::Done, $this->stepState());
    }
}
