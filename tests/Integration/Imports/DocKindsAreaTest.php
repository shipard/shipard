<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Module\Imports\Core\Actions\ApproveProposedAction;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\AreaTelling;
use Shipard\Module\Imports\Core\Ui\Preview\AreaPreviews;
use Shipard\Module\Imports\Core\Ui\Preview\PreviewContext;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithDocKinds;

/**
 * Oblast Druhy dokladů kroku Příprava dokladů a pravidla účtování jako
 * závislé záznamy druhů (#185 D157, D159–D161) nad konektorem
 * `WithDocKinds`: druh `DK1` (faktura vydaná) s pravidlem „311 →
 * `311<prefix>`“, `DK2` ve zdroji v archivu, `DK3` (faktura přijatá)
 * s pravidlem „321 → `321<prefix>`“; druh položky `X` s pravidlem „518 →
 * `518<prefix>`“; řady `N1` (výběr, `DK1`), `N2` (pevný druh `DK1`), `N3`
 * (výběr, `DK3`); doklady řady `N1` s druhem `DK1`.
 */
class DocKindsAreaTest extends RecordsTestCase
{
    private const AREA = self::AREA_DOC_KINDS;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::DOC_KINDS, self::ACCOUNTING_RULES] as $table) {
            if (!isset($this->tables[$table])) {
                $this->markTestSkipped("Zdroj dat nemá tabulku {$table}.");
            }
        }
        $this->useDocKinds();
    }

    // ── fixture ─────────────────────────────────────────────────────────────

    /**
     * Snímek, období od roku 2023, roky a účty převedené ze zdroje,
     * bankovní účty a střediska ručně; Druhy dokladů a Číselné řady
     * otevřené.
     *
     * @param array<string, array{0: string, 1?: string}> $accounts rozhodnutí účtu (bez prefixu) místo „založit“ — [akce, cíl bez prefixu]
     */
    private function prepare(array $accounts = []): void
    {
        $this->loadSnapshot();
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId());
        $this->openAreas(self::AREA, self::AREA_NUMBER_SERIES);
        $this->refresh();
        $this->mode(self::FY, AreaMode::Source);
        $this->finish(self::FY);
        $this->mode(self::ACC, AreaMode::Source);
        foreach ($this->entries(self::ACC) as $key => $entry) {
            $decision = $accounts[$key] ?? ['create'];
            $this->decideEntry(self::ACC, $entry, $decision[0], isset($decision[1]) ? $this->account($decision[1]) : null);
        }
        $this->finish(self::ACC);
        $areas = new AreaStore($this->db);
        foreach ([self::BA, self::CC] as $area) {
            $areas->setMode($area, AreaMode::Manual, self::USER);
            $areas->setLocked($area, true, self::USER);
        }
    }

    /** Druhy dokladů rozhodnuté podle návrhů a převedené. */
    private function convertKinds(): void
    {
        $this->mode(self::AREA, AreaMode::Source);
        $this->approve(self::AREA);
        $this->convertClean(self::AREA);
    }

    /** @return array<string, array{type: string, state: int, origin: ?string}> druhy dokladů testu pod kódem bez prefixu */
    private function kinds(): array
    {
        $kinds = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [code]', self::DOC_KINDS, $this->prefix . '%') as $row) {
            $kinds[$this->short((string) $row['code'])] = [
                'type' => (string) $row['doc_type'],
                'state' => (int) $row['docState'],
                'origin' => $row['source_ref'] === null ? null : $row['source_kind'] . ':' . $this->short((string) $row['source_ref']),
            ];
        }
        return $kinds;
    }

    private function kindId(string $code): int
    {
        return (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [code] = %s', self::DOC_KINDS, $this->prefix . $code);
    }

    /** @return array<string, list<mixed>> pravidla testu pod klíčem bez prefixu: [syntetika, účet, druh dokladu, druh položky, stav, původ] */
    private function rules(): array
    {
        $rules = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [source_ref] LIKE %s ORDER BY [source_ref]', self::ACCOUNTING_RULES, $this->prefix . '%') as $row) {
            $rules[$this->short((string) $row['source_ref'])] = [
                (string) $row['synthetic'],
                $row['account'] === null ? null : (int) $row['account'],
                $row['doc_kind'] === null ? null : (int) $row['doc_kind'],
                $row['item_kind'] === null ? null : (int) $row['item_kind'],
                (int) $row['docState'],
                (string) $row['source_kind'],
            ];
        }
        return $rules;
    }

    private function accountId(string $synthetic): int
    {
        return (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s AND [docState] = 40', self::ACCOUNTS, $this->account($synthetic));
    }

    /** @return array<string, array{0: ?string, 1: ?int}> řady testu ze zdroje pod klíčem bez prefixu: [režim druhu, druh] */
    private function seriesKinds(): array
    {
        $series = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [source_ref] LIKE %s ORDER BY [source_ref]', self::NUMBER_SERIES, $this->prefix . '%') as $row) {
            $series[$this->short((string) $row['source_ref'])] = [
                $row['doc_kind_mode'] === null ? null : (string) $row['doc_kind_mode'],
                $row['doc_kind'] === null ? null : (int) $row['doc_kind'],
            ];
        }
        return $series;
    }

    /** @return list<array{0: string, 1: string}> nálezy převodu jako [druh, klíč bez prefixu] */
    private function findingsOf(AreaConvertResult $result): array
    {
        return array_map(
            fn (AreaConvertFinding $finding): array => [$finding->kind, $this->short($finding->sourceKey)],
            $result->findings,
        );
    }

    private function state(string $area = self::AREA): ?AreaState
    {
        return $this->converter()->status($this->source())->area($area)?->state;
    }

    // ── Druhy dokladů a jejich pravidla ─────────────────────────────────────

    public function testKindsAreCreatedWithTheirRules(): void
    {
        $this->prepare();
        $this->convertKinds();

        $this->assertSame([
            'DK1' => ['type' => 'invno', 'state' => 40, 'origin' => self::KIND . ':DK1'],
            // Druh, který zdroj vede v archivu, vzniká v archivu (D142).
            'DK2' => ['type' => 'invno', 'state' => 70, 'origin' => self::KIND . ':DK2'],
            'DK3' => ['type' => 'invni', 'state' => 40, 'origin' => self::KIND . ':DK3'],
        ], $this->kinds());
        // Pravidlo patří k druhu, cíl je účet z mapy účtů, původ má klíč řádku konektoru.
        $this->assertSame([
            'DK1-311' => ['311', $this->accountId('311'), $this->kindId('DK1'), null, 40, self::KIND],
            'DK3-321' => ['321', $this->accountId('321'), $this->kindId('DK3'), null, 40, self::KIND],
        ], $this->rules());
        $this->assertSame(AreaState::Ready, $this->state());

        // Náhled oblasti: účty z pravidel číslem a názvem účtu, ne id.
        $status = $this->converter()->status($this->source())->area(self::AREA);
        $this->assertNotNull($status);
        $previews = new AreaPreviews(new PreviewContext(
            $this->db,
            $this->tables,
            $this->config,
            'cs',
            new FeedTexts($this->config, 'imports.core.pageTexts', 'cs'),
            new AreaTelling($this->config, 'cs'),
            TestSystemConnector::KIND,
        ));
        $rows = [];
        foreach ($previews->blocks($status) as $block) {
            if ($block['type'] === 'table') {
                foreach ($block['rows'] as $row) {
                    $rows[$this->short((string) $row['code'])] = $row['_list_economy_accounting_rules'] ?? null;
                }
            }
        }
        // Druh v archivu náhled nevypisuje (jen živé řádky).
        $this->assertSame(['DK1' => $this->account('311') . ' — Odběratelé', 'DK3' => $this->account('321') . ' — Dodavatelé'], $rows);

        // Druhý běh nic nezapíše.
        $again = $this->converter()->convert($this->source(), self::AREA);
        $this->assertSame(['unchanged' => 3], array_filter($again->counts));
        $this->assertTrue($again->isClean());
    }

    /** Odkaz na účet, který vyřešit nejde, je nález závislého řádku — druh vznikne bez pravidla. */
    public function testUnresolvedAccountOfTheRuleIsAFinding(): void
    {
        $this->prepare(['311' => ['skip']]);
        $this->mode(self::AREA, AreaMode::Source);
        $this->approve(self::AREA);

        $result = $this->converter()->convert($this->source(), self::AREA);
        $this->assertSame([[AreaConvertFinding::UNRESOLVED, 'DK1']], $this->findingsOf($result));
        $this->assertSame(['DK1', 'DK2', 'DK3'], array_keys($this->kinds()));
        $this->assertSame(['DK3-321'], array_keys($this->rules()));
        $this->assertNotSame(AreaState::Ready, $this->state());
    }

    /** Pravidlo, které odmítne jeho dokument (duplicita), je nález a oblast se nepřevede. */
    public function testRuleRefusedByItsDocumentIsAFinding(): void
    {
        $this->useDocKinds(new WithDocKinds(duplicateRule: true));
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Source);
        $this->approve(self::AREA);

        $result = $this->converter()->convert($this->source(), self::AREA);
        $this->assertSame([[AreaConvertFinding::FAILED, 'DK1']], $this->findingsOf($result));
        $this->assertStringContainsString('Stejné pravidlo už existuje', $result->findings[0]->message);
        $this->assertSame([[], []], [$this->kinds(), $this->rules()]);
        $this->assertNotSame(AreaState::Ready, $this->state());
    }

    // ── Druhy položek ───────────────────────────────────────────────────────

    /** Druh položky, který převod zakládá, nese pravidlo; zmapovaný druh pravidlo nedostane. */
    public function testItemKindCreatedByTheConversionCarriesItsRule(): void
    {
        $this->prepare();
        $this->openAreas(self::AREA_ITEM_KINDS);
        $this->mode(self::AREA_ITEM_KINDS, AreaMode::Standard);
        $this->convertClean(self::AREA_ITEM_KINDS);
        $this->refresh();
        $this->approve(self::AREA_ITEM_KINDS);
        $entries = $this->entries(self::AREA_ITEM_KINDS);
        $mappedTarget = substr((string) $entries['S']['target_ref'], 1);

        // „Zmapovat“ na existující druh: pravidlo nevzniká.
        $this->decideEntry(self::AREA_ITEM_KINDS, $entries['X'], 'map', $mappedTarget);
        $this->convertClean(self::AREA_ITEM_KINDS);
        $this->assertSame([], $this->rules());

        // „Založit“: druh s pravidlem s podmínkou druh položky.
        $this->decideEntry(self::AREA_ITEM_KINDS, $entries['X'], 'create');
        $this->convertClean(self::AREA_ITEM_KINDS);
        $kind = (int) $this->db->fetchSingle('SELECT [id] FROM [economy_items_kinds] WHERE [code] = %s', $this->prefix . 'X');
        $this->assertGreaterThan(0, $kind);
        $this->assertSame(['X-518' => ['518', $this->accountId('518'), null, $kind, 40, self::KIND]], $this->rules());
    }

    /**
     * Schválit návrhy (#225 D20): návrh „zmapovat“ u druhu položek, který
     * ve zdroji nese pravidlo účtování, pravidlo nepřevede — potvrzení to
     * řekne předem, stejně nad oblastí, mapou i zdrojem. Počítá jen
     * položky, které se schválí; ve způsobu „ze zdroje“ větu neříká.
     */
    public function testApprovingProposalsSaysHowManyKindsLoseTheirRules(): void
    {
        $this->prepare();
        $this->openAreas(self::AREA_ITEM_KINDS);
        $this->mode(self::AREA_ITEM_KINDS, AreaMode::Standard);
        $this->convertClean(self::AREA_ITEM_KINDS);
        $this->refresh();
        $entries = $this->entries(self::AREA_ITEM_KINDS);
        $mapId = (int) $this->map(self::AREA_ITEM_KINDS)['id'];
        // Druh X má ve zdroji pravidlo účtování; návrh ho mapuje na výchozí druh.
        $this->assertNotEmpty($entries['X']['create_children']['economy_accounting_rules'] ?? null);
        $target = substr((string) $entries['S']['target_ref'], 1);
        $propose = fn (array $change): bool => $this->db->updateWhere(MapStore::ENTRIES, $change + [
            'state' => 'proposed', 'action' => 'map', 'target_ref' => '@' . $target, 'proposed_by' => 'sameType', 'present' => 1, 'need' => 2,
        ], '[id] = %i', (int) $entries['X']['id']) >= 0;
        $propose([]);

        $context = new RecordActionContext(AreaStore::TABLE, $this->db, $this->config, $this->dsConfig, 'cs', userId: self::USER, isAdmin: true);
        $confirm = fn (string $table, int $id): string => (string) (new class ($this->connectors(), $this->plan()) extends ApproveProposedAction {
            use TestSystemActionWiring;
        })->describe($table, (array) $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', $table, $id), $context)->confirm;
        $sentence = 'U 1 druhu se nepřevedou jejich pravidla účtování. Zachováš je volbou Ze starého systému v Co chci převést.';
        $areaId = (int) $this->area(self::AREA_ITEM_KINDS)['id'];

        $this->assertStringEndsWith("\n" . $sentence, $confirm(AreaStore::TABLE, $areaId));
        $this->assertStringEndsWith("\n" . $sentence, $confirm(MapStore::MAPS, $mapId));
        $this->assertStringContainsString("\n" . $sentence, $confirm(RawRegistry::SOURCES, $this->sourceId()));
        $this->assertSame(1, $this->store->proposedMapsWithChildren($mapId));

        // Položka, kterou výběr nepotřebuje, se neschvaluje — a věta ji nepočítá.
        $propose(['need' => 0]);
        $this->assertSame(0, $this->store->proposedMapsWithChildren($mapId));
        $this->assertStringNotContainsString('pravidla účtování', $confirm(MapStore::MAPS, $mapId));
        // Návrh „založit“ pravidla převede — věta se netýká.
        $propose(['action' => 'create', 'target_ref' => null, 'proposed_by' => 'create']);
        $this->assertStringNotContainsString('pravidla účtování', $confirm(MapStore::MAPS, $mapId));
        // Druh bez pravidla ve zdroji nic neztrácí.
        $propose(['create_children' => null]);
        $this->assertStringNotContainsString('pravidla účtování', $confirm(MapStore::MAPS, $mapId));

        // Ve způsobu „ze zdroje“ se druhy zakládají i s pravidly — věta se neříká ani u návrhu „zmapovat“.
        $propose(['create_children' => json_encode($entries['X']['create_children'], JSON_THROW_ON_ERROR)]);
        $this->assertStringContainsString($sentence, $confirm(MapStore::MAPS, $mapId));
        (new AreaStore($this->db))->setMode(self::AREA_ITEM_KINDS, AreaMode::Source, self::USER);
        $this->assertStringNotContainsString('pravidla účtování', $confirm(MapStore::MAPS, $mapId));
    }

    /**
     * Bez Dokladů pravidlo druhu položky, jehož účet se nepřevádí, nevzniká
     * — a není to nález (#225 D7). Souhrn řekne, kolik jich čeká. (Řádek,
     * který už v cíli je, kryje unit test plánu.)
     */
    public function testRuleOfAnItemKindWaitsForItsAccountWithoutDocuments(): void
    {
        $this->prepare(['518' => ['skip']]);
        $this->openAreas(self::AREA_ITEM_KINDS);
        $this->mode(self::AREA_ITEM_KINDS, AreaMode::Standard);
        $this->convertClean(self::AREA_ITEM_KINDS);
        $this->refresh();
        $this->approve(self::AREA_ITEM_KINDS);
        $this->decideEntry(self::AREA_ITEM_KINDS, $this->entries(self::AREA_ITEM_KINDS)['X'], 'create');

        // S Doklady v rozsahu je účet pravidla, který se nepřevádí, nález.
        $result = $this->converter()->convert($this->source(), self::AREA_ITEM_KINDS);
        $this->assertSame([[AreaConvertFinding::UNRESOLVED, 'X']], $this->findingsOf($result));
        $this->assertSame(0, $result->skippedChildren);

        (new AreaStore($this->db))->setMode(self::AREA_DOCUMENTS, AreaMode::Skip, self::USER);
        $result = $this->convertClean(self::AREA_ITEM_KINDS);
        $this->assertSame(1, $result->skippedChildren);
        $this->assertStringContainsString('čekají na rozhodnutí v jiné mapě: 1', ConvertTelling::result($this->config, $result));
        $this->assertSame([], $this->rules());
        $kind = (int) $this->db->fetchSingle('SELECT [id] FROM [economy_items_kinds] WHERE [code] = %s', $this->prefix . 'X');
        $this->assertGreaterThan(0, $kind);
        $this->assertSame(AreaState::Ready, $this->state(self::AREA_ITEM_KINDS));
        $status = $this->converter()->status($this->source())->area(self::AREA_ITEM_KINDS);
        $this->assertStringContainsString(
            'závislé záznamy čekají na rozhodnutí v jiné mapě: 1',
            (string) (new AreaTelling($this->config, 'cs'))->notWaitedFor($status),
        );

        // Rozhodnutý a převedený účet pravidlo doplní.
        $this->decideEntry(self::ACC, $this->entries(self::ACC)['518'], 'create');
        $this->convertClean(self::ACC);
        $result = $this->convertClean(self::AREA_ITEM_KINDS);
        $this->assertSame(0, $result->skippedChildren);
        $this->assertSame(['X-518' => ['518', $this->accountId('518'), null, $kind, 40, self::KIND]], $this->rules());
    }

    // ── Číselné řady ────────────────────────────────────────────────────────

    public function testSeriesTakeTheKindFromTheMapOfKinds(): void
    {
        $this->prepare();
        $this->convertKinds();
        $this->mode(self::AREA_NUMBER_SERIES, AreaMode::Source);
        $this->approve(self::AREA_NUMBER_SERIES, skipUnmapped: true);
        $this->convertClean(self::AREA_NUMBER_SERIES);

        $this->assertSame([
            'N1' => ['choose', $this->kindId('DK1')],
            'N2' => ['fixed', $this->kindId('DK1')],
            'N3' => ['choose', $this->kindId('DK3')],
        ], $this->seriesKinds());
    }

    /**
     * Druhy dokladů se nepřevádějí (D159): řada s výběrem druhu dostane
     * prázdný druh bez nálezu, řadu s pevným druhem odmítne její dokument.
     */
    public function testSeriesOfKindsThatAreNotConvertedHaveNoKind(): void
    {
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Skip);
        (new AreaStore($this->db))->setLocked(self::AREA, true, self::USER);
        $this->mode(self::AREA_NUMBER_SERIES, AreaMode::Source);
        $this->approve(self::AREA_NUMBER_SERIES, skipUnmapped: true);

        $result = $this->converter()->convert($this->source(), self::AREA_NUMBER_SERIES);
        $this->assertSame([[AreaConvertFinding::FAILED, 'N2']], $this->findingsOf($result));
        $this->assertStringContainsString('pevným druhem', $result->findings[0]->message);

        $this->decideEntry(self::AREA_NUMBER_SERIES, $this->entries(self::AREA_NUMBER_SERIES)['N2'], 'skip');
        $this->convertClean(self::AREA_NUMBER_SERIES);
        $this->assertSame(['N1' => ['choose', null], 'N3' => ['choose', null]], $this->seriesKinds());
    }

    /** Položka „Nepřevádět“ v mapě druhů: řada s výběrem druhu bez druhu, ostatní s druhem. */
    public function testSeriesOfAKindThatIsNotConvertedHasNoKind(): void
    {
        $this->useDocKinds(new WithDocKinds(seriesKinds: ['N1' => ['choose', 'DK1'], 'N3' => ['choose', 'DK3']]));
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Source);
        $this->approve(self::AREA);
        $this->decideEntry(self::AREA, $this->entries(self::AREA)['DK1'], 'skip');
        $this->convertClean(self::AREA);
        $this->assertSame(['DK2', 'DK3'], array_keys($this->kinds()));

        $this->mode(self::AREA_NUMBER_SERIES, AreaMode::Source);
        $this->approve(self::AREA_NUMBER_SERIES, skipUnmapped: true);
        $this->convertClean(self::AREA_NUMBER_SERIES);
        // N2 nese jen výchozí režim tabulky, výběr druhu.
        $this->assertSame(['N1' => ['choose', null], 'N2' => ['choose', null], 'N3' => ['choose', $this->kindId('DK3')]], $this->seriesKinds());
    }

    // ── Doklady ─────────────────────────────────────────────────────────────

    public function testDocumentsTakeTheKindFromTheMapOfKinds(): void
    {
        $this->prepareDocuments();
        $this->runRecords();

        // Řada N1: druh z pokynu; řada N3: pokyn druh nenese, doklad dostane
        // výchozí druh řady (`_resolve.defaults`); řada N2 doklady nemá.
        $kinds = $this->documentKinds();
        $this->assertNotSame([], $kinds['N1'] ?? []);
        $this->assertSame([$this->kindId('DK1')], array_values(array_unique($kinds['N1'])));
        $this->assertSame([$this->kindId('DK3')], array_values(array_unique($kinds['N3'] ?? [])));
    }

    /** Druhy dokladů se nepřevádějí: doklad nemá druh (D161, D115). */
    public function testDocumentsOfKindsThatAreNotConvertedHaveNoKind(): void
    {
        $this->useDocKinds(new WithDocKinds(seriesKinds: ['N1' => ['choose', 'DK1'], 'N3' => ['choose', 'DK3']]));
        $this->docKindsMode = AreaMode::Skip;
        $this->prepareDocuments();
        $this->runRecords();

        $kinds = $this->documentKinds();
        $this->assertNotSame([], $kinds['N1'] ?? []);
        foreach ($kinds as $series => $ofSeries) {
            $this->assertSame([null], array_values(array_unique($ofSeries)), $series);
        }
    }

    /** @return array<string, list<?int>> druh převedených dokladů podle řady (klíč řady ve zdroji bez prefixu) */
    private function documentKinds(): array
    {
        $series = [];
        foreach ($this->db->fetchAll('SELECT [id], [source_ref] FROM %n WHERE [source_ref] LIKE %s', self::NUMBER_SERIES, $this->prefix . '%') as $row) {
            $series[(int) $row['id']] = $this->short((string) $row['source_ref']);
        }
        $kinds = [];
        foreach ($this->heads() as $head) {
            $kinds[$series[(int) $head['number_series']] ?? '?'][] = $head['doc_kind'] === null ? null : (int) $head['doc_kind'];
        }
        return $kinds;
    }

    // ── Zdroj dat, kde je Příprava dokladů už hotová ────────────────────────

    /**
     * U6: Příprava dokladů je hotová a zamčená dřív, než zdroj mapu druhů
     * dostal. Nová oblast jde rozhodnout, převést a zamknout bez odemčení
     * řad; řady pak nesou druh jako zamčená oblast k převedení.
     */
    public function testNewAreaIsConvertedWhileTheSeriesAreLocked(): void
    {
        $this->useTestConnector();
        $this->prepareDocuments();
        // Zdroj dostane druhy dokladů na řadách: nová obnova map.
        $this->useDocKinds();
        $this->refresh();
        $this->assertTrue($this->converter()->status($this->source())->area(self::AREA_NUMBER_SERIES)?->locked);
        // Nový účet zdroje (cíl pravidla druhu DK1) čeká na rozhodnutí — zamčená
        // oblast Účty ho převede bez odemčení.
        $this->decideEntry(self::ACC, $this->entries(self::ACC)['311'], 'create');
        $this->convertClean(self::ACC);

        $this->openAreas(self::AREA);
        $this->assertSame(AreaState::Undecided, $this->state());
        $this->convertKinds();
        (new AreaLocks($this->db, $this->plan()))->lock($this->converter()->status($this->source()), self::AREA, self::USER);
        $this->assertSame(AreaState::Done, $this->state());

        // Řady jsou zamčené a čekají na převod — Převést doplní druh.
        $this->assertSame(AreaState::LockedToConvert, $this->state(self::AREA_NUMBER_SERIES));
        $this->convertClean(self::AREA_NUMBER_SERIES);
        $this->assertSame([
            'N1' => ['choose', $this->kindId('DK1')],
            'N2' => ['fixed', $this->kindId('DK1')],
            'N3' => ['choose', $this->kindId('DK3')],
        ], $this->seriesKinds());
        $this->assertTrue($this->converter()->status($this->source())->area(self::AREA_NUMBER_SERIES)?->locked);
    }
}
