<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Module\Imports\Core\Command\ImportMapsRefreshCommand;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Obnova map zdroje převodu proti skutečné surové databázi (#185 task U5,
 * U6, U11): mapy a položky s návrhy všech tří druhů, rozhodnutí člověka,
 * nový snímek a změna prvního převáděného roku.
 */
class MapRefreshTest extends ImportMapsTestCase
{
    // Id map konektoru `testSystem` — literály, protože třída konektoru se
    // načítá až po registraci kořene fixtur v setUp().
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';

    public function testRefreshCreatesMapsAndEntriesWithProposals(): void
    {
        $this->targetCostCenter('A');
        $this->targetBankAccount('X');
        $this->loadSnapshot();

        $result = $this->refresher()->refresh($this->code);

        // Bez zvoleného roku se počítá za celou historii.
        $this->assertNull($result->periodFrom);
        $this->assertSame('2026-11-29', $result->periodTo);
        $this->assertSame([self::CC, self::BA, 'accounts'], array_map(static fn ($map) => $map->mapId, $result->maps));
        $this->assertSame([4, 0, 0], [$result->maps[0]->created, $result->maps[0]->updated, $result->maps[0]->vanished]);
        $this->assertSame(3, $result->maps[1]->created);
        $this->assertSame(['proposed' => 4], $result->maps[0]->byState);
        $this->assertSame(['map' => 1, 'create' => 2, 'skip' => 1], $result->maps[0]->byAction);
        $this->assertSame(['proposed' => 1, 'unmapped' => 2], $result->maps[1]->byState);

        $map = $this->map(self::CC);
        $this->assertSame('economy_codebooks_cost_centers', $map['target_table']);
        // Oblast plánu převodu — výchozí je id mapy (#185 D66).
        $this->assertSame('costCenters', $map['area']);
        $this->assertSame('block', $map['policy']);
        $this->assertNull($map['period_from']);
        $this->assertNotNull($map['refreshed_at']);

        // Střediska smějí „založit“ navrhovat, bankovní účty ne.
        $this->assertSame([
            'A' => 'proposed/map/@A/sameCode',
            'B' => 'proposed/create/-/create',
            'C' => 'proposed/create/-/create',
            'D' => 'proposed/skip/-/unused',
        ], $this->decisions(self::CC));
        $this->assertSame([
            'X' => 'proposed/map/@X/sameCode',
            'Y' => 'unmapped/-/-/-',
            'Z' => 'unmapped/-/-/-',
        ], $this->decisions(self::BA));

        $entries = $this->entries(self::CC);
        $this->assertSame($this->prefix . 'A — Vývoj', $entries['A']['source_label']);
        $this->assertEquals(
            ['count' => 3, 'countTotal' => 3, 'amount' => 6500.0, 'firstUse' => '2022-03-10', 'lastUse' => '2024-01-15', 'lastUseTotal' => '2024-01-15'],
            $entries['A']['stats'],
        );
        $this->assertEquals(['count' => 0, 'countTotal' => 0], $entries['D']['stats']);
        $this->assertSame([1, 1, 1, 0], array_map('intval', array_column($entries, 'used_in_period')));
        $this->assertSame([1, 1, 1, 1], array_map('intval', array_column($entries, 'present')));
        $this->assertSame(['code' => $this->prefix . 'B', 'name' => 'Obchod'], $entries['B']['create_values']);
        $this->assertSame($this->prefix . 'B', $entries['B']['same_code_candidate']);
    }

    public function testSecondRefreshChangesNothingAndKeepsHumanDecisions(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);

        // Člověk rozhodl jinak než návrh: A nepřevádět, D ručně na cíl A.
        $entries = $this->entries(self::CC);
        $this->store->updateEntry((int) $entries['A']['id'], [
            'state' => 'approved', 'action' => 'skip', 'target_ref' => null, 'proposed_by' => 'user',
        ]);
        $this->store->updateEntry((int) $entries['D']['id'], [
            'state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A', 'proposed_by' => 'user',
        ]);
        // Schválený návrh heuristiky je také rozhodnutí.
        $this->store->updateEntry((int) $entries['B']['id'], ['state' => 'approved']);
        $before = $this->entries(self::CC);

        $result = $this->refresher()->refresh($this->code);

        $this->assertSame([0, 4, 0], [$result->maps[0]->created, $result->maps[0]->updated, $result->maps[0]->vanished]);
        // Nic se nezapsalo — ani čas změny.
        $this->assertEquals($before, $this->entries(self::CC));
        $this->assertSame([
            'A' => 'approved/skip/-/user',
            'B' => 'approved/create/-/create',
            'C' => 'proposed/create/-/create',
            'D' => 'approved/map/@A/user',
        ], $this->decisions(self::CC));
    }

    public function testProposalFollowsTheTargetUntilAHumanDecides(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['A']);

        // Středisko mezitím v cíli vzniklo → návrh se při obnově přepočítá.
        $this->targetCostCenter('A');
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/map/@A/sameCode', $this->decisions(self::CC)['A']);

        // Návrh AI obnova nechává být.
        $this->store->updateEntry((int) $this->entries(self::CC)['C']['id'], [
            'state' => 'proposed', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A', 'proposed_by' => 'ai', 'reason' => 'merged branch',
        ]);
        $this->refresher()->refresh($this->code);
        $entry = $this->entries(self::CC)['C'];
        $this->assertSame(['ai', 'merged branch'], [$entry['proposed_by'], $entry['reason']]);
    }

    public function testNewSnapshotAddsNewValuesAndKeepsVanishedOnes(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);

        $this->loadSnapshot('converter-next.sql');
        $result = $this->refresher()->refresh($this->code);

        $this->assertSame([1, 3, 1], [$result->maps[0]->created, $result->maps[0]->updated, $result->maps[0]->vanished]);
        $entries = $this->entries(self::CC);
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], array_keys($entries));
        // Zmizelá hodnota zůstává v evidenci i se svým návrhem (D23).
        $this->assertSame(0, (int) $entries['D']['present']);
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['D']);
        $this->assertSame(1, (int) $entries['E']['present']);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['E']);
        $this->assertSame(1, $entries['E']['stats']['count']);

        // Vrátí-li se hodnota do snímku, je zase přítomná.
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $entries = $this->entries(self::CC);
        $this->assertSame([1, 0], [(int) $entries['D']['present'], (int) $entries['E']['present']]);
    }

    public function testFirstConvertedYearNarrowsTheStatistics(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['C']);

        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
        $result = $this->refresher()->refresh($this->code);

        $this->assertSame('2023-01-01', $result->periodFrom);
        $this->assertSame('2023-01-01', substr((string) $this->map(self::CC)['period_from'], 0, 10));

        // Hodnoty použité jen v roce 2022 jsou v období nepoužité (D34).
        $entries = $this->entries(self::CC);
        $this->assertSame([1, 1, 0, 0], array_map('intval', array_column($entries, 'used_in_period')));
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['C']);
        $this->assertEquals(['count' => 0, 'countTotal' => 2, 'lastUseTotal' => '2022-11-05'], $entries['C']['stats']);
        $this->assertEquals(
            ['count' => 2, 'countTotal' => 3, 'amount' => 5500.0, 'firstUse' => '2023-02-14', 'lastUse' => '2024-01-15', 'lastUseTotal' => '2024-01-15'],
            $entries['A']['stats'],
        );
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::BA)['Z']);
    }

    public function testSkippedMapIsRefreshedWithoutProposals(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);

        // Politiku mění člověk; obnova ji nevrací na výchozí hodnotu konektoru.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[id] = %i', (int) $this->map(self::CC)['id']);
        $result = $this->refresher()->refresh($this->code, self::CC);

        $this->assertCount(1, $result->maps);
        $this->assertSame('skip', $this->map(self::CC)['policy']);
        $this->assertSame(['unmapped' => 4], $result->maps[0]->byState);
        $this->assertSame(['none' => 4], $result->maps[0]->byAction);
        // Statistika zůstává podkladem pro rozhodnutí.
        $this->assertSame(3, $this->entries(self::CC)['A']['stats']['count']);
    }

    public function testRefreshNeedsAnActiveSnapshotAConnectorAndAKnownMap(): void
    {
        try {
            $this->refresher()->refresh($this->code);
            $this->fail('zdroj bez snímku');
        } catch (RawSnapshotUnavailable $e) {
            $this->assertStringContainsString('raw-load', $e->getMessage());
        }

        $this->loadSnapshot();
        try {
            $this->refresher(new ImportConnectors())->refresh($this->code);
            $this->fail('zdroj bez konektoru');
        } catch (ConnectorMissing $e) {
            $this->assertStringContainsString("'testSystem' has no connector", $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("has no map 'projects'");
        $this->refresher()->refresh($this->code, 'projects');
    }

    public function testCommandPrintsTheResultAsJsonAndText(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $refresher = $this->refresher();
        $command = fn (): ImportMapsRefreshCommand => new class ($refresher, $this->dsConfig, $this->db) extends ImportMapsRefreshCommand {
            public function __construct(private readonly MapRefresher $refresher, mixed ...$args)
            {
                parent::__construct(...$args);
            }

            protected function createRefresher(\Shipard\Core\Config\DataSourceConfig $config, \Shipard\Core\Database\DataSourceConnection $db): MapRefresher
            {
                return $this->refresher;
            }

            protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
            {
            }
        };

        [$exit, $display] = $this->runCommand($command(), ['code' => $this->code->code(), '--json' => true]);
        $this->assertSame(0, $exit, $display);
        $data = json_decode($display, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->code->code(), $data['source']);
        $this->assertSame(['from' => null, 'to' => '2026-11-29'], $data['period']);
        $this->assertSame(
            ['map' => self::CC, 'targetTable' => 'economy_codebooks_cost_centers', 'policy' => 'block', 'entries' => 4, 'new' => 4, 'updated' => 0, 'vanished' => 0],
            array_slice($data['maps'][0], 0, 7),
        );

        [$exit, $display] = $this->runCommand($command(), ['code' => $this->code->code(), '--map' => self::BA]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('bankAccounts → economy_codebooks_bank_accounts [block]: 3 entries (new 0, updated 3, vanished 0)', $display);
        $this->assertStringNotContainsString('costCenters', $display);

        [$exit, $display] = $this->runCommand($command(), ['code' => 'testSystem-missing']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Error:', $display);
    }
}
