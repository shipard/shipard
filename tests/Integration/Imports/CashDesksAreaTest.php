<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithCashDesks;

/**
 * Oblast Pokladny kroku Číselníky (#185 D141–D143) nad konektorem
 * `WithCashDesks`: pokladna `K1` platná, `K2` ve zdroji v archivu
 * (`createArchived`), `K3` nikdy nepoužitá. Účet v účetnictví berou
 * z mapy účtů (`211<prefix>`).
 *
 * Převod oblastí běží s událostmi dokumentů jako v produkci — řady
 * pokladního dokladu a prodejky zakládá pokladně handler `docs.core`
 * při jejím uložení V pořádku.
 */
class CashDesksAreaTest extends RecordsTestCase
{
    private const AREA = self::AREA_CASH_DESKS;
    private const STEP = 'codebooks';

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->tables[self::CASH_DESKS])) {
            $this->markTestSkipped('Zdroj dat nemá tabulku ' . self::CASH_DESKS . '.');
        }
        $this->useCashDesks();
    }

    // ── fixture ─────────────────────────────────────────────────────────────

    /**
     * Snímek, období od roku 2023, roky a účty převedené ze zdroje (účet
     * pokladen `211<prefix>` založený) a oblast Pokladny otevřená.
     */
    private function prepare(): void
    {
        $this->loadSnapshot();
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId());
        $this->openAreas(self::AREA);
        $this->refresh();
        $this->mode(self::FY, AreaMode::Source);
        $this->finish(self::FY);
        $this->mode(self::ACC, AreaMode::Source);
        foreach ($this->entries(self::ACC) as $entry) {
            $this->decideEntry(self::ACC, $entry, 'create');
        }
        $this->finish(self::ACC);
    }

    /** Pokladny rozhodnuté podle návrhů a převedené. */
    private function convertFromTheSource(): void
    {
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Source);
        $this->approve(self::AREA);
        $this->convertClean(self::AREA);
    }

    private function state(string $area = self::AREA): ?AreaState
    {
        return $this->converter()->status($this->source())->area($area)?->state;
    }

    private function stepState(string $stepId): ?StepState
    {
        foreach ($this->converter()->status($this->source())->steps as $step) {
            if ($step->step->id === $stepId) {
                return $step->state;
            }
        }
        return null;
    }

    /**
     * Pokladny testu v cíli pod kódem bez prefixu.
     *
     * @return array<string, array<string, mixed>>
     */
    private function desks(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [code]', self::CASH_DESKS, $this->prefix . '%') as $row) {
            $rows[$this->short((string) $row['code'])] = $row;
        }
        return $rows;
    }

    /**
     * Pokladny zkráceně: stav, původ, klíč ve zdroji bez prefixu, výchozí,
     * měna, číslo účtu v účetnictví bez prefixu.
     *
     * @return array<string, list<mixed>>
     */
    private function desksBrief(): array
    {
        return array_map(
            fn (array $row): array => [
                (int) $row['docState'],
                $row['source_kind'],
                $this->short((string) $row['source_ref']),
                (int) $row['is_default'],
                $row['currency'],
                $row['accounting_account'] === null ? null : str_replace(
                    $this->prefix,
                    '',
                    (string) $this->db->fetchSingle('SELECT [number] FROM %n WHERE [id] = %i', self::ACCOUNTS, (int) $row['accounting_account']),
                ),
            ],
            $this->desks(),
        );
    }

    /**
     * Řady vázané na pokladny testu: `<kód pokladny bez prefixu>/<typ>` →
     * kód řady bez prefixu, kód v čísle bez prefixu, vzorec, restart, stav
     * a původ.
     *
     * @return array<string, list<mixed>>
     */
    private function deskSeries(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT s.*, d.[code] AS [desk_code] FROM %n s JOIN %n d ON d.[id] = s.[cash_desk] WHERE d.[code] LIKE %s ORDER BY d.[code], s.[doc_type]',
            self::NUMBER_SERIES,
            self::CASH_DESKS,
            $this->prefix . '%',
        );
        $series = [];
        foreach ($rows as $row) {
            $series[$this->short((string) $row['desk_code']) . '/' . $row['doc_type']] = [
                str_replace($this->prefix, '', (string) $row['code']),
                $this->short((string) $row['doc_number_code']),
                $row['doc_number_pattern'],
                $row['reset_scope'],
                (int) $row['docState'],
                $row['source_kind'],
            ];
        }
        return $series;
    }

    /** @return array<string, list<mixed>> řady, které má dostat pokladna `K1` i `K2` */
    private static function expectedSeries(): array
    {
        $series = [];
        foreach (['K1', 'K2'] as $desk) {
            foreach (['cash', 'cashreg'] as $type) {
                $series[$desk . '/' . $type] = [$type . '-' . $desk, $desk, '%D%C%y%5', 'fiscal_year', 40, null];
            }
        }
        return $series;
    }

    // ── Ze zdroje ──────────────────────────────────────────────────────────

    public function testDesksOfTheSourceAreProposedByTheirUse(): void
    {
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Source);

        $this->assertSame(
            ['K1' => 'proposed/create/-/create', 'K2' => 'proposed/create/-/create', 'K3' => 'proposed/skip/-/unused'],
            $this->decisions(self::AREA),
        );
        // Příznak „založit v archivu“ nese položka, ne rozhodnutí (D142).
        $this->assertSame(
            ['K1' => 0, 'K2' => 1, 'K3' => 0],
            array_map(static fn (array $entry): int => (int) $entry['create_archived'], $this->entries(self::AREA)),
        );
        $this->assertSame(AreaState::ToDecide, $this->state());
    }

    /** D141–D143: platná pokladna V pořádku, pokladna v archivu V archívu, obě s řadami. */
    public function testDesksAreCreatedWithTheirSeriesAndTheArchivedOneStaysInTheArchive(): void
    {
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Source);
        $this->approve(self::AREA);
        $this->assertSame(AreaState::ToConvert, $this->state());

        $result = $this->convertClean(self::AREA);

        $this->assertTrue($result->written);
        $this->assertSame(2, $result->count(AreaDiffGroup::Create));
        $this->assertSame(
            [
                'K1' => [40, self::KIND, 'K1', 1, 'czk', '211'],
                'K2' => [70, self::KIND, 'K2', 0, 'czk', '211'],
            ],
            $this->desksBrief(),
        );
        // Řady pokladního dokladu a prodejky vznikly s pokladnou — i té v archivu,
        // a zůstaly aktivní jako po archivaci pokladny člověkem (D143). Původ nemají.
        $this->assertSame(self::expectedSeries(), $this->deskSeries());
        $this->assertSame(AreaState::Ready, $this->state());

        // Druhé Převést: pokladnu v archivu neobnoví a nic nezapíše.
        $desks = $this->desks();
        $again = $this->convertClean(self::AREA);
        $this->assertSame(
            [0, 0, 0, 0],
            array_map($again->count(...), [AreaDiffGroup::Create, AreaDiffGroup::Update, AreaDiffGroup::Archive, AreaDiffGroup::Restore]),
        );
        $this->assertEquals($desks, $this->desks());
        $this->assertSame(self::expectedSeries(), $this->deskSeries());

        (new AreaLocks($this->db, $this->plan()))->lock($this->converter()->status($this->source()), self::AREA, self::USER);
        $this->assertSame(AreaState::Done, $this->state());
    }

    /** D142: živý řádek pokladny v archivu jde zpět do archivu, řádek z koše také. */
    public function testArchivedDeskIsHeldInTheArchive(): void
    {
        $this->convertFromTheSource();
        $id = (int) $this->desks()['K2']['id'];

        // Někdo pokladnu obnovil.
        $this->db->updateWhere(self::CASH_DESKS, ['docState' => 40, 'docStateMain' => 3], '[id] = %i', $id);
        $this->assertSame(AreaState::ToConvert, $this->state());
        $result = $this->convertClean(self::AREA);
        $this->assertSame([1, 0], [$result->count(AreaDiffGroup::Archive), $result->count(AreaDiffGroup::Restore)]);
        $this->assertSame(70, (int) $this->desks()['K2']['docState']);

        // Někdo ji smazal — z koše se vrací do archivu, ne mezi platné.
        $this->db->updateWhere(self::CASH_DESKS, ['docState' => 90, 'docStateMain' => 5], '[id] = %i', $id);
        $result = $this->convertClean(self::AREA);
        $this->assertSame([0, 1], [$result->count(AreaDiffGroup::Archive), $result->count(AreaDiffGroup::Restore)]);
        $this->assertSame(70, (int) $this->desks()['K2']['docState']);
        $this->assertSame(AreaState::Ready, $this->state());
        // Platná pokladna zůstala, řady se nezdvojily.
        $this->assertSame(40, (int) $this->desks()['K1']['docState']);
        $this->assertSame(self::expectedSeries(), $this->deskSeries());
    }

    /** Příznak nese položka mapy a obnova map ho drží podle zdroje — změna je změna hodnoty. */
    public function testFlagOfTheArchiveFollowsTheSource(): void
    {
        $this->convertFromTheSource();
        $flags = fn (): array => array_map(static fn (array $entry): int => (int) $entry['create_archived'], $this->entries(self::AREA));
        $this->assertSame(['K1' => 0, 'K2' => 1, 'K3' => 0], $flags());

        // Zdroj pokladnu K2 z archivu vrátil: rozhodnutí zůstává, Převést ji obnoví.
        $restored = new ImportConnectors([TestSystemConnector::KIND => new WithCashDesks(archived: [])]);
        $this->refresher($restored)->refresh($this->code);
        $this->assertSame(['K1' => 0, 'K2' => 0, 'K3' => 0], $flags());
        $this->assertSame('approved/create/-/create', $this->decisions(self::AREA)['K2']);
        $this->assertSame(AreaState::ToConvert, $this->state());
        $result = $this->convertClean(self::AREA);
        $this->assertSame([0, 1], [$result->count(AreaDiffGroup::Archive), $result->count(AreaDiffGroup::Restore)]);
        $this->assertSame(40, (int) $this->desks()['K2']['docState']);

        // A zase zpět do archivu.
        $this->refresh();
        $this->assertSame(['K1' => 0, 'K2' => 1, 'K3' => 0], $flags());
        $result = $this->convertClean(self::AREA);
        $this->assertSame([1, 0], [$result->count(AreaDiffGroup::Archive), $result->count(AreaDiffGroup::Restore)]);
        $this->assertSame(70, (int) $this->desks()['K2']['docState']);
        $this->assertSame(self::expectedSeries(), $this->deskSeries());
    }

    // ── Přestavět z rozhodnutí ────────────────────────────────────────────────────────

    /** Po resetu cíle postaví Převést vše pokladny i jejich řady znovu z rozhodnutí. */
    public function testConvertAllRebuildsTheDesksAfterTheReset(): void
    {
        $this->convertFromTheSource();
        (new AreaStore($this->db))->setLocked(self::AREA, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state());
        $before = $this->desksBrief();

        // Reset zdroje dat: pokladny i jejich řady jsou pryč; rozhodnutí, způsob a zámek zůstávají.
        $ids = array_map(static fn (array $row): int => (int) $row['id'], array_values($this->desks()));
        $this->db->deleteWhere(self::NUMBER_SERIES, '[cash_desk] IN %in', $ids);
        $this->db->deleteWhere(self::CASH_DESKS, '[id] IN %in', $ids);
        $this->assertSame(AreaState::LockedToConvert, $this->state());

        $results = $this->converter()->convertAll($this->source());

        $byArea = [];
        foreach ($results as $result) {
            $byArea[$result->area->id] = [$result->written, $result->isClean(), $result->count(AreaDiffGroup::Create)];
        }
        $this->assertSame([true, true, 2], $byArea[self::AREA] ?? null);
        $this->assertSame($before, $this->desksBrief());
        $this->assertSame(self::expectedSeries(), $this->deskSeries());
        $this->assertSame(AreaState::Done, $this->state());
    }

    // ── Číselné řady ───────────────────────────────────────────────────────

    /**
     * D143: řady vzniklé s pokladnou původ nemají a oblast Číselné řady je
     * nepočítá — ve způsobu „výchozí Shipardu“ ani „ze zdroje“ z nich
     * nevzniká rozdíl ani stav Data z jiného způsobu.
     */
    public function testSeriesOfTheDesksStayOutsideTheNumberSeriesArea(): void
    {
        $this->convertFromTheSource();
        (new AreaStore($this->db))->setLocked(self::AREA, true, self::USER);
        $this->mode(self::BA, AreaMode::Manual);
        (new AreaStore($this->db))->setLocked(self::BA, true, self::USER);
        $this->mode(self::CC, AreaMode::Skip);
        (new AreaStore($this->db))->setLocked(self::CC, true, self::USER);
        $this->openAreas(self::AREA_NUMBER_SERIES);
        $series = $this->deskSeries();

        $this->mode(self::AREA_NUMBER_SERIES, AreaMode::Standard);
        $this->assertNotSame(AreaState::Mismatch, $this->state(self::AREA_NUMBER_SERIES));
        $result = $this->converter()->convert($this->source(), self::AREA_NUMBER_SERIES);
        $this->assertNull($result->refused);
        $this->assertSame($series, $this->deskSeries());
        $this->assertNotSame(AreaState::Mismatch, $this->state(self::AREA_NUMBER_SERIES));

        $this->mode(self::AREA_NUMBER_SERIES, AreaMode::Source);
        $this->approve(self::AREA_NUMBER_SERIES, skipUnmapped: true);
        $result = $this->convertClean(self::AREA_NUMBER_SERIES);
        // Ze zdroje vznikly jen řady mapy řad — tři řady faktur.
        $this->assertSame(3, $result->count(AreaDiffGroup::Create));
        $this->assertSame($series, $this->deskSeries());
        $this->assertSame(AreaState::Ready, $this->state(self::AREA_NUMBER_SERIES));
    }

    // ── Zdroj dat, kde je krok Číselníky už hotový ─────────────────────────

    /**
     * Nová oblast na zdroji dat, kde převod došel dál: krok Číselníky
     * přestane být hotový a navazující kroky čekají, zamčené oblasti ale
     * zůstávají zamčené. Oblast jde rozhodnout, převést a označit Hotovo
     * i tak — zamyká se rozhodnutí, ne krok.
     */
    public function testNewAreaIsFinishedWhileTheFollowingStepsAreLocked(): void
    {
        $this->prepare();
        $areas = new AreaStore($this->db);
        foreach ([self::BA, self::CC] as $area) {
            $areas->setMode($area, AreaMode::Manual, self::USER);
            $areas->setLocked($area, true, self::USER);
        }
        // Příprava dokladů je hotová a zamčená (základ testu), Pokladny nerozhodnuté.
        $status = $this->converter()->status($this->source());
        $this->assertSame(AreaState::Undecided, $status->area(self::AREA)?->state);
        $this->assertTrue($status->area(self::AREA_NUMBER_SERIES)?->locked);
        $this->assertNotSame(StepState::Done, $this->stepState(self::STEP));
        $this->assertSame(StepState::Locked, $this->stepState('docsPrep'));

        $this->mode(self::AREA, AreaMode::Source);
        $this->approve(self::AREA);
        $this->convertClean(self::AREA);
        (new AreaLocks($this->db, $this->plan()))->lock($this->converter()->status($this->source()), self::AREA, self::USER);

        $this->assertSame(AreaState::Done, $this->state());
        $this->assertSame(StepState::Done, $this->stepState(self::STEP));
        $this->assertSame(StepState::Done, $this->stepState('docsPrep'));
        $this->assertTrue($this->converter()->status($this->source())->area(self::AREA_NUMBER_SERIES)?->locked);
        $this->assertSame([40, 70], [(int) $this->desks()['K1']['docState'], (int) $this->desks()['K2']['docState']]);
    }

    /** Volitelná oblast: „nepřevádí se“ nic nezakládá a krok je hotový. */
    public function testSkippedAreaCreatesNothing(): void
    {
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Skip);

        $this->assertSame([], $this->desks());
        $this->assertSame([], $this->deskSeries());
        $this->assertNotSame(AreaState::ToDecide, $this->state());
    }
}
