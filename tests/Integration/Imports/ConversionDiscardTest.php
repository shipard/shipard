<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionDiscard;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\DiscardPlan;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Zahození rozhodnutí převodu (#196 D148, D149): plán říká, co by se
 * zahodilo, provedení smaže mapy zdroje s položkami, vrátí oblasti na
 * nerozhodnuto, zruší první rok a smaže parametry Nastavení z plánu —
 * v jedné transakci. Mapy zamčeného zdroje, ostatní nastavení ani snímky
 * se nemění. Úlohu Začít od začátku (reset a upgrade k tomu) hlídá
 * `StartOverJobTest`.
 */
class ConversionDiscardTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    /** Klíč Nastavení mimo plán převodu — zahození ho nechá. */
    private const OTHER_KEY = 'imports.test.discardKeep';

    private SourceCode $otherCode;
    private int $otherMapId;

    protected function setUp(): void
    {
        parent::setUp();
        // Zamčený zdroj z dřívějška s vlastní mapou — nejdřív, otevřený smí být jen jeden (D75).
        $this->otherCode = $this->newSource();
        $other = $this->registry->createSource($this->otherCode, 'Earlier source');
        $this->lockSource($this->otherCode);
        $this->otherMapId = (int) $this->store->ensureMap((int) $other['id'], new MapDefinition(self::CC, 'Cost centers', self::COST_CENTERS, area: self::CC))['id'];
        $this->store->insertEntry($this->otherMapId, 'OLD', ['state' => EntryState::Approved->value, 'action' => 'skip']);
    }

    protected function onTearDown(): void
    {
        (new SettingsStore($this->db))->delete(self::OTHER_KEY);
        parent::onTearDown();
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    private function sourceId(): int
    {
        return (int) $this->sourceRow($this->code)['id'];
    }

    private function discard(?SettingsStore $settings = null): ConversionDiscard
    {
        return new ConversionDiscard($this->db, ConversionPlan::forDataSource(null, $this->dsConfig), $settings);
    }

    /**
     * Snímek, první rok, mapy s rozhodnutími a návrhy AI, oblasti se
     * způsobem a Hotovo (ze `setUp` rodiče), parametry Nastavení z plánu
     * a jeden klíč mimo plán.
     */
    private function prepare(): void
    {
        $this->loadSnapshot();
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId());
        $this->refresher()->refresh($this->code);

        // Dvě schválená rozhodnutí a dva návrhy AI (jeden z nich schválený).
        $cc = $this->entries(self::CC);
        $ba = $this->entries(self::BA);
        $this->store->updateEntry((int) $cc['A']['id'], ['state' => EntryState::Approved->value, 'action' => 'create', 'proposed_by' => EntryProposer::Ai->value]);
        $this->store->updateEntry((int) $cc['B']['id'], ['state' => EntryState::Approved->value, 'action' => 'skip']);
        $this->store->updateEntry((int) array_values($ba)[0]['id'], ['state' => EntryState::Proposed->value, 'proposed_by' => EntryProposer::Ai->value]);

        // Parametry z plánu: dva v kroku Úvodní nastavení (třetí nerozhodnutý),
        // parametr osnovy a parametr způsobu Účtů (`economy.accountChartSeed` dává setUp).
        $this->openParameters(['economy.fiscalYearStartMonth' => 1, 'economy.homeCurrency' => 'czk']);
        $settings = new SettingsStore($this->db);
        $settings->set('economy.accountChart', 'default');
        $settings->set(self::OTHER_KEY, 'stays');
    }

    /** @return array<string, int> počty řádků map a položek zdroje */
    private function mapRows(int $sourceId): array
    {
        $maps = (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [source] = %i', MapStore::MAPS, $sourceId);
        $entries = (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM %n WHERE [map] IN (SELECT [id] FROM %n WHERE [source] = %i)',
            MapStore::ENTRIES,
            MapStore::MAPS,
            $sourceId,
        );
        return ['maps' => $maps, 'entries' => $entries];
    }

    /** @return array<string, mixed> */
    private function sourceById(int $sourceId): array
    {
        return $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, $sourceId) ?? [];
    }

    // ── Plán ───────────────────────────────────────────────────────────────

    public function testPlanCountsWhatWouldBeDiscarded(): void
    {
        $this->prepare();
        $sourceId = $this->sourceId();
        $rows = $this->mapRows($sourceId);
        $this->assertGreaterThan(1, $rows['maps']);
        $this->assertGreaterThan(2, $rows['entries']);

        // Schválená: dvě z testu a odvozená rozhodnutí fiskálních let z obnovy map (D72).
        $approved = (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM %n e JOIN %n m ON m.[id] = e.[map] WHERE m.[source] = %i AND e.[state] = %s',
            MapStore::ENTRIES,
            MapStore::MAPS,
            $sourceId,
            EntryState::Approved->value,
        );
        $this->assertGreaterThanOrEqual(2, $approved);

        $plan = $this->discard()->plan($sourceId);

        $this->assertSame([$rows['maps'], $rows['entries'], $approved, 2], [$plan->maps, $plan->entries, $plan->approved, $plan->aiProposals]);
        // Oblasti z rodičovského setUp: způsob Ručně a Hotovo; oblast Parametry otevřená.
        $areaRows = (new AreaStore($this->db))->rows();
        $decided = count(array_filter($areaRows, static fn (array $row): bool => AreaStore::modeOf($row) !== AreaMode::Undecided));
        $locked = count(array_filter($areaRows, AreaStore::isLocked(...)));
        $this->assertGreaterThan(0, $locked);
        $this->assertSame([$decided, $locked, '2023', null], [$plan->decidedAreas, $plan->lockedAreas, $plan->firstYear, $plan->scope]);
        // Vybraný rozsah převodu je rozhodnutí také (#225 D6).
        $this->registry->setScope($sourceId, ['persons', 'documents']);
        $this->assertSame(['persons', 'documents'], $this->discard()->plan($sourceId)->scope);
        // Jen klíče plánu s hodnotou, v pořadí plánu: nerozhodnutý parametr ani klíč mimo plán tu nejsou.
        $this->assertSame(
            ['economy.fiscalYearStartMonth', 'economy.homeCurrency', 'economy.accountChart', 'economy.accountChartSeed'],
            $plan->settings,
        );

        // Mapa zamčeného zdroje se nepočítá.
        $this->assertSame(['maps' => 1, 'entries' => 1], $this->mapRows((int) $this->sourceRow($this->otherCode)['id']));
    }

    public function testPlanOfAFreshSourceIsEmpty(): void
    {
        $this->loadSnapshot();
        $this->openParameters();
        $settings = new SettingsStore($this->db);
        foreach (['economy.accountChart', 'economy.accountChartSeed'] as $key) {
            $settings->set($key, null);
        }
        $this->openAreas(...array_keys((new AreaStore($this->db))->rows()));

        $plan = $this->discard()->plan($this->sourceId());

        $this->assertSame([0, 0, 0, 0, 0, 0, null, []], [
            $plan->maps, $plan->entries, $plan->approved, $plan->aiProposals, $plan->decidedAreas, $plan->lockedAreas, $plan->firstYear, $plan->settings,
        ]);
        $this->expectException(\RuntimeException::class);
        $this->discard()->plan(999_999_999);
    }

    // ── Provedení ──────────────────────────────────────────────────────────

    public function testExecuteDiscardsTheDecisionsAndLeavesTheRest(): void
    {
        $this->prepare();
        $sourceId = $this->sourceId();
        $snapshot = $this->activeSnapshot($this->code);
        $before = $this->mapRows($sourceId);
        $this->registry->setScope($sourceId, ['persons', 'documents']);
        $this->registry->setUsageFrom($sourceId, '2022-01-01');
        $plan = $this->discard()->plan($sourceId);

        $result = $this->discard()->execute($sourceId, $plan);

        $this->assertSame([$before['maps'], $before['entries'], 2, true, 4, true], [$result->maps, $result->entries, $result->aiProposals, $result->firstYearCleared, $result->settings, $result->scopeCleared]);
        $this->assertSame(
            "Discarded: {$before['maps']} map(s) with {$before['entries']} entries (2 AI proposals), {$result->areas} area(s) reset, first year cleared, scope cleared, 4 setting(s) cleared.",
            $result->summary(),
        );

        // Mapy zdroje pryč, mapa zamčeného zdroje zůstala.
        $this->assertSame(['maps' => 0, 'entries' => 0], $this->mapRows($sourceId));
        $this->assertSame(['maps' => 1, 'entries' => 1], $this->mapRows((int) $this->sourceRow($this->otherCode)['id']));

        // Oblasti nerozhodnuté, odemčené a bez stop po převodu — řádky zůstaly.
        $rows = (new AreaStore($this->db))->rows();
        $this->assertSame($result->areas, count($rows));
        $this->assertGreaterThan(0, count($rows));
        foreach ($rows as $areaId => $row) {
            $this->assertSame(AreaMode::Undecided, AreaStore::modeOf($row), $areaId);
            $this->assertFalse(AreaStore::isLocked($row), $areaId);
            foreach (['proposed_mode', 'proposed_reason', 'mode_by', 'mode_at', 'locked_by', 'locked_at', 'converted_at', 'convert_findings'] as $column) {
                $this->assertNull($row[$column], "{$areaId}.{$column}");
            }
        }

        // První rok, rozsah i používané období zrušené; zdroj dál otevřený a jeho snímek aktivní.
        $source = $this->sourceById($sourceId);
        $this->assertSame([null, null, 'open'], [$source['first_fiscal_year'], $source['convert_from'], $source['state']]);
        $this->assertSame([null, null], [$source['scope'], $source['usage_from']]);
        $this->assertSame($snapshot['id'], $this->activeSnapshot($this->code)['id']);

        // Parametry plánu smazané, klíč mimo plán zůstal.
        $settings = new SettingsStore($this->db);
        $this->assertSame(
            ['economy.fiscalYearStartMonth' => null, 'economy.homeCurrency' => null, 'economy.accountChart' => null, 'economy.accountChartSeed' => null, self::OTHER_KEY => 'stays'],
            $settings->getMany([...$plan->settings, self::OTHER_KEY]),
        );

        // Druhé zahození nemá co dělat.
        $again = $this->discard()->execute($sourceId, $this->discard()->plan($sourceId));
        $this->assertSame([0, 0, 0, false, 0, false], [$again->maps, $again->entries, $again->aiProposals, $again->firstYearCleared, $again->settings, $again->scopeCleared]);
        $this->assertSame("Discarded: 0 map(s) with 0 entries (0 AI proposals), {$again->areas} area(s) reset, 0 setting(s) cleared.", $again->summary());
    }

    public function testFailureInTheMiddleLeavesEverything(): void
    {
        $this->prepare();
        $sourceId = $this->sourceId();
        $before = $this->mapRows($sourceId);
        $this->registry->setScope($sourceId, ['persons']);
        $this->registry->setUsageFrom($sourceId, '2022-01-01');
        $plan = $this->discard()->plan($sourceId);
        $throwing = new class ($this->db) extends SettingsStore {
            public function delete(string $key): void
            {
                throw new \RuntimeException('settings table is locked');
            }
        };

        try {
            $this->discard($throwing)->execute($sourceId, $plan);
            $this->fail('zahození mělo skončit chybou');
        } catch (\RuntimeException $e) {
            $this->assertSame('settings table is locked', $e->getMessage());
        }

        // Transakce vrátila mapy, oblasti i první rok.
        $this->assertSame($before, $this->mapRows($sourceId));
        $this->assertSame($plan->approved, $this->discard()->plan($sourceId)->approved);
        $this->assertSame('2023', $this->sourceById($sourceId)['first_fiscal_year']);
        $this->assertSame(['persons'], $this->discard()->plan($sourceId)->scope);
        $this->assertSame('2022-01-01', SourceScope::ofSource($this->sourceById($sourceId))->usageFrom);
        $this->assertGreaterThan(0, $this->discard()->plan($sourceId)->lockedAreas);
    }

    public function testLockedSourceIsRefused(): void
    {
        $this->prepare();
        $sourceId = $this->sourceId();
        $this->lockSource($this->code);
        $plan = $this->discard()->plan($sourceId);
        $this->assertInstanceOf(DiscardPlan::class, $plan);

        try {
            $this->discard()->execute($sourceId, $plan);
            $this->fail('zamčený zdroj se nezahazuje');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('is locked', $e->getMessage());
        }
        $this->assertGreaterThan(0, $this->mapRows($sourceId)['maps']);
    }
}
