<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Ui\SourcesViewer;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Test\ImportConnector\TestTransport;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Přehled převodu = detail zdroje převodu (#185 D40, task U2–U4, U7):
 * upozornění „Další krok“ v jednotlivých stavech, taby Roky a Mapy
 * s počty ze syntetického snímku a detail, který se nerozbije bez snímku,
 * bez konektoru ani při chybě konektoru.
 */
class ImportOverviewTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const AC = 'accounts';

    private ConfigRuntime $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
    }

    private function sourceId(): int
    {
        return (int) $this->sourceRow($this->code)['id'];
    }

    /** @return array<string, mixed> detail zdroje, jak ho staví viewer */
    private function detail(?ImportConnectors $connectors = null, ?DataSourceConfig $dsConfig = null, ?JobLog $jobs = null): array
    {
        $viewer = new class ($this->db, RawRegistry::SOURCES, $connectors ?? $this->connectors(), $jobs) extends SourcesViewer {
            public function __construct($db, string $table, private readonly ImportConnectors $registry, private readonly ?JobLog $testJobs)
            {
                parent::__construct($db, $table);
            }

            protected function jobs(): JobLog
            {
                return $this->testJobs ?? parent::jobs();
            }

            protected function connectors(): ImportConnectors
            {
                return $this->registry;
            }

            protected function transports(): ImportTransports
            {
                return new ImportTransports([TestTransport::TYPE => new TestTransport()]);
            }
        };
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($dsConfig ?? $this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);

        return $viewer->renderDetail($this->sourceId());
    }

    /**
     * @param array<string, mixed> $detail
     * @return array<string, mixed> obsah tabu
     */
    private function tab(array $detail, string $id): array
    {
        foreach ($detail['tabs'] as $tab) {
            if ($tab['id'] === $id) {
                return $tab['content'];
            }
        }
        $this->fail("tab {$id}");
    }

    /**
     * @param array<string, mixed> $content
     * @return array<string, mixed> první blok daného typu (i uvnitř `composite`)
     */
    private function block(array $content, string $type): array
    {
        foreach ($content['type'] === 'composite' ? $content['blocks'] : [$content] as $block) {
            if ($block['type'] === $type) {
                return $block;
            }
        }
        $this->fail("blok {$type}");
    }

    /** @return array<string, mixed> upozornění „Další krok“ */
    private function nextStep(?ImportConnectors $connectors = null): array
    {
        return $this->block($this->tab($this->detail($connectors), 'overview'), 'notice');
    }

    private function chooseYear(string $year, string $from): void
    {
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => $year, 'convert_from' => $from], '[id] = %i', $this->sourceId());
    }

    /** @param array<string, mixed> $values */
    private function updateEntries(string $mapId, array $values): void
    {
        foreach ($this->entries($mapId) as $entry) {
            $this->store->updateEntry((int) $entry['id'], $values);
        }
    }

    // ── Další krok ─────────────────────────────────────────────────────────

    public function testNextStepFollowsTheConversion(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();

        // Bez roku: úvodní nastavení.
        $step = $this->nextStep();
        $this->assertSame(['info', 'Další krok: úvodní nastavení'], [$step['tone'], $step['title']]);

        // Rok je zvolený, mapy ještě neexistují.
        $this->chooseYear('2023', '2023-01-01');
        $this->assertSame('Další krok: obnovit mapy', $this->nextStep()['title']);

        // Po obnově: co rozhodnout, po druzích návrhu.
        $this->refresher()->refresh($this->code);
        $step = $this->nextStep();
        $this->assertSame(['info', 'Další krok: rozhodnout položky map (13)'], [$step['tone'], $step['title']]);
        $items = implode("\n", $step['items']);
        $this->assertStringContainsString('Nezmapováno: 2', $items);
        $this->assertStringContainsString('Návrhy „stejný kód“: 1', $items);
        // Účty: 395 a 799 jsou od roku 2023 nepoužité, čtyři použité v cíli chybí.
        $this->assertStringContainsString('Návrhy „nepoužito“: 5', $items);
        $this->assertStringContainsString('Návrhy „založit“: 5', $items);

        // Vypnutá mapa a položka, která ve snímku chybí, rozhodnutí nepotřebují.
        $this->updateEntries(self::CC, ['state' => 'approved', 'action' => 'skip', 'proposed_by' => 'user']);
        $this->assertSame('Další krok: rozhodnout položky map (9)', $this->nextStep()['title']);
        $this->updateEntries(self::AC, ['state' => 'approved', 'action' => 'skip', 'proposed_by' => 'user']);
        $this->assertSame('Další krok: rozhodnout položky map (3)', $this->nextStep()['title']);
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[id] = %i', (int) $this->map(self::BA)['id']);
        $this->store->updateEntry((int) $this->entries(self::CC)['D']['id'], ['state' => 'unmapped', 'action' => null, 'proposed_by' => null, 'present' => 0]);
        $step = $this->nextStep();
        $this->assertSame(['success', 'Mapy jsou rozhodnuté'], [$step['tone'], $step['title']]);

        // Jiné období, nebo obnova starší než aktivní snímek = obnovit mapy.
        $this->chooseYear('2024', '2024-01-01');
        $this->assertSame('Další krok: obnovit mapy', $this->nextStep()['title']);
        $this->chooseYear('2023', '2023-01-01');
        $this->assertSame('Mapy jsou rozhodnuté', $this->nextStep()['title']);
        $this->db->updateWhere(MapStore::MAPS, ['refreshed_at' => new \DateTimeImmutable('2000-01-01 00:00:00')], '[source] = %i', $this->sourceId());
        $this->assertSame('Další krok: obnovit mapy', $this->nextStep()['title']);
    }

    public function testBlockingStepsComeFirst(): void
    {
        $this->loadSnapshot();
        $snapshotId = (int) $this->registry->activeSnapshot($this->sourceId())['id'];

        // Snímek načtený dřív, než načtení mazalo tajemství.
        $redacted = $this->registry->snapshot($snapshotId)['redacted'];
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['redacted' => null], '[id] = %i', $snapshotId);
        $step = $this->nextStep();
        $this->assertSame(['warning', 'Další krok: načíst nový balík'], [$step['tone'], $step['title']]);

        // Konektor má přednost před stavem snímku, snímek před konektorem.
        $step = $this->nextStep(new ImportConnectors());
        $this->assertSame(['warning', 'Další krok: zapnout konektor'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('testSystem', $step['text']);

        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'dropped'], '[id] = %i', $snapshotId);
        $detail = $this->detail(new ImportConnectors());
        $step = $this->block($this->tab($detail, 'overview'), 'notice');
        $this->assertSame(['warning', 'Další krok: načíst snímek'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('shpd-ds raw-load', $step['text']);
        // Bez snímku detail drží: taby jsou všechny, Roky a Mapy řeknou proč jsou prázdné.
        $this->assertSame(['overview', 'years', 'maps', 'snapshots', 'jobs'], array_column($detail['tabs'], 'id'));
        $this->assertSame('notice', $this->tab($detail, 'years')['type']);
        $this->assertSame('empty', $this->tab($detail, 'maps')['type']);
        $this->assertSame('notice', $this->tab($this->detail(), 'years')['type']);

        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'active', 'redacted' => $redacted], '[id] = %i', $snapshotId);
    }

    // ── Roky ───────────────────────────────────────────────────────────────

    public function testYearsTabShowsTheYearsOfTheSource(): void
    {
        $this->loadSnapshot();

        // Bez zvoleného roku jen tabulka, o převádění se nic netvrdí.
        $years = $this->tab($this->detail(), 'years');
        $this->assertSame('table', $years['type']);
        $this->assertSame(
            [['Rok 2022', '3', null], ['Rok 2023', '3', null], ['Rok 2024', '2', null]],
            array_map(static fn (array $row): array => [$row['name'], $row['docs'], $row['converted']], $years['rows']),
        );

        $this->chooseYear('2023', '2023-01-01');
        $years = $this->tab($this->detail(), 'years');
        $this->assertSame([['label' => 'První převáděný rok: Rok 2023', 'style' => 'primary']], $this->block($years, 'badges')['items']);
        $rows = $this->block($years, 'table')['rows'];
        $this->assertSame(['Ne', 'Ano', 'Ano'], array_column($rows, 'converted'));
        $this->assertSame('01.01.2022 – 31.12.2022', $rows[0]['period']);
        $this->assertSame(['muted', null, null], array_map(static fn (array $row): ?string => $row['_class'] ?? null, $rows));
    }

    public function testConnectorFailureDoesNotBreakTheDetail(): void
    {
        $this->loadSnapshot();
        $failing = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                throw new \RuntimeException('fiscal years table is missing');
            }

            public function maps(): array
            {
                return (new TestSystemConnector())->maps();
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };

        $detail = $this->detail(new ImportConnectors([TestSystemConnector::KIND => $failing]));
        $years = $this->tab($detail, 'years');
        $this->assertSame(['notice', 'danger'], [$years['type'], $years['tone']]);
        $this->assertStringNotContainsString('fiscal years table is missing', (string) json_encode($detail));
        // Zbytek detailu se vykreslil.
        $this->assertSame('Další krok: úvodní nastavení', $this->block($this->tab($detail, 'overview'), 'notice')['title']);
        $this->assertSame('table', $this->tab($detail, 'snapshots')['type']);
        $this->assertStringContainsString('fiscal years table is missing', (string) file_get_contents($this->dsPath . '/shipard.log'));
    }

    // ── Mapy a souhrn ──────────────────────────────────────────────────────

    public function testMapsTabCountsEntriesByStateAndProposal(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->store->updateEntry((int) $this->entries(self::CC)['A']['id'], ['state' => 'approved']);
        $this->store->updateEntry((int) $this->entries(self::CC)['D']['id'], ['state' => 'approved', 'present' => 0]);

        $maps = $this->tab($this->detail(), 'maps');
        $this->assertSame('table', $maps['type']);
        $rows = array_column($maps['rows'], null, 'map');
        $pick = static fn (array $row): array => [$row['policy'], $row['total'], $row['unmapped'], $row['proposed'], $row['approved'], $row['skipped'], $row['absent']];
        $this->assertSame(
            ['Nepřevést a ohlásit', '4', '0', '2 — nepoužito v období 1 · v cíli chybí 1', '1', '1', '1'],
            $pick($rows['Střediska']),
        );
        $this->assertSame(
            ['Nepřevést a ohlásit', '3', '2', '1 — nepoužito v období 1', '0', '0', '0'],
            $pick($rows['Bankovní účty']),
        );
        $this->assertSame(SourcesViewer::MAPS_VIEWER, $rows['Střediska']['_action']['target']['viewerId']);

        // Vypnutá volitelná mapa × mapa, kterou člověk nepoužívá; jiné období = neaktuální.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[source] = %i', $this->sourceId());
        $this->chooseYear('2024', '2024-01-01');
        $maps = $this->tab($this->detail(), 'maps');
        $this->assertSame('warning', $this->block($maps, 'notice')['tone']);
        $rows = array_column($this->block($maps, 'table')['rows'], null, 'map');
        $this->assertSame(['vypnuto', 'Mapu nepoužívat'], [$rows['Střediska']['policy'], $rows['Bankovní účty']['policy']]);
        $this->assertStringEndsWith('— neaktuální', $rows['Střediska']['refreshed']);
    }

    public function testOverviewSummarizesTheSnapshotAndThePeriod(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);

        $detail = $this->detail();
        $groups = [];
        foreach ($this->block($this->tab($detail, 'overview'), 'properties')['groups'] as $group) {
            $groups[$group['title']] = array_column($group['items'], 'value', 'label');
        }
        $this->assertSame(['Snímek', 'Přílohy', 'Tajemství', 'Konektor', 'Přenos', 'Období', 'Mapy', 'Zdroj'], array_keys($groups));
        // Zdroj bez párování v main.json se načítá ručně.
        $this->assertSame(['Druh přenosu' => 'ruční načtení (shpd-ds raw-load)'], $groups['Přenos']);
        $this->assertSame(['6', '37'], [$groups['Snímek']['Tabulek'], $groups['Snímek']['Řádků']]);
        $this->assertSame('Nebylo co mazat', $groups['Tajemství']['Vymazání']);
        $this->assertSame('testSystem', $groups['Konektor']['Druh zdroje']);
        // První rok názvem z konektoru, ne klíčem.
        $this->assertSame('Rok 2023', $groups['Období']['První převáděný rok']);
        $this->assertStringStartsWith('01.01.2023 → ', $groups['Období']['Převáděné období']);
        $this->assertSame('3', $groups['Mapy']['Map']);
        // Přehled neopakuje hlavičku.
        $values = array_merge(...array_values(array_map('array_values', $groups)));
        $this->assertNotContains($detail['title'], $values);
        $this->assertNotContains($detail['subtitle'], $values);

        // Bez konektoru to souhrn řekne u druhu zdroje.
        $overview = $this->tab($this->detail(new ImportConnectors()), 'overview');
        $this->assertStringContainsString('testSystem — chybí konektor', (string) json_encode($overview, JSON_UNESCAPED_UNICODE));
    }

    // ── Přenos ─────────────────────────────────────────────────────────────

    /**
     * Skupina Přenos z Přehledu a upozornění „Další krok“ nad konfigurací
     * s danou sekcí `importSources`.
     *
     * @param array<string, mixed> $pairing položka sekce pro zdroj testu
     * @return array{array<string, string>, array<string, mixed>}
     */
    private function transferOf(array $pairing): array
    {
        $this->sandboxConfig();
        $main = $this->sandboxMain();
        $main['importSources'] = [$this->code->code() => $pairing];
        file_put_contents($this->dsPath . '/config/main.json', json_encode($main));

        $overview = $this->tab($this->detail(null, new DataSourceConfig($this->dsPath)), 'overview');
        foreach ($this->block($overview, 'properties')['groups'] as $group) {
            if ($group['title'] === 'Přenos') {
                return [array_column($group['items'], 'value', 'label'), $this->block($overview, 'notice')];
            }
        }
        $this->fail('Přehled nemá skupinu Přenos');
    }

    public function testOverviewShowsThePairingAndTheMatchingNextStep(): void
    {
        // Zdroj spárovaný příkazem raw-source ještě před prvním snímkem.
        $this->registry->createSource($this->code, null);

        [$transfer, $step] = $this->transferOf(['transport' => TestTransport::TYPE, 'remote' => 'old']);
        $this->assertSame(['Druh přenosu' => TestTransport::TYPE, 'Vzdálený server' => 'old'], $transfer);
        $this->assertSame(['warning', 'Další krok: načíst snímek'], [$step['tone'], $step['title']]);
        // Spárovaný zdroj se načítá akcí v detailu, ne z konzole (D57).
        $this->assertSame('Zdroj nemá aktivní snímek. Spusť akci Načíst nový snímek.', $step['text']);

        // Párování, které nejde použít (přenos nastavení odmítne), je vidět —
        // akce se nenabízí a důvod vypíše příkaz správce serveru.
        [$transfer, $step] = $this->transferOf(['transport' => TestTransport::TYPE, 'remote' => 'OLD']);
        $this->assertSame(
            ['Druh přenosu' => TestTransport::TYPE, 'Vzdálený server' => 'OLD', 'Párování' => 'nejde použít — proč, vypíše shpd-ds raw-source list'],
            $transfer,
        );
        $this->assertStringContainsString('napojení na vzdálený zdroj nejde použít', $step['text']);
        $this->assertStringContainsString('shpd-ds raw-source list', $step['text']);
        $this->assertStringNotContainsString('Načíst nový snímek', $step['text']);

        // Položka bez platného tvaru.
        [$transfer] = $this->transferOf(['remote' => 'old']);
        $this->assertSame('neplatná položka v config/main.json', $transfer['Druh přenosu']);
        $this->assertSame('nejde použít — proč, vypíše shpd-ds raw-source list', $transfer['Párování']);

        // Bez párování zůstává ruční načtení; napojení nastavuje správce serveru (D54).
        $overview = $this->tab($this->detail(), 'overview');
        $text = $this->block($overview, 'notice')['text'];
        $this->assertStringContainsString('Napojení nastavuje správce serveru (shpd-ds raw-source set)', $text);
        $this->assertStringContainsString('shpd-ds raw-load <balík>', $text);
    }

    // ── Úlohy (D61) ────────────────────────────────────────────────────────

    /** Evidence úloh s hodinami, které jde posunout za lhůtu na start procesu. */
    private function jobLog(string $clock = 'now'): JobLog
    {
        return new JobLog(
            $this->db,
            // Zámek zdroje v testu nikdo nedrží.
            static fn (string $code): bool => false,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable($clock),
        );
    }

    /**
     * @param array<string, mixed> $detail
     * @return array<string, string>|null položky skupiny Poslední úloha v Přehledu
     */
    private function lastJob(array $detail): ?array
    {
        foreach ($this->block($this->tab($detail, 'overview'), 'properties')['groups'] as $group) {
            if ($group['title'] === 'Poslední úloha') {
                return array_column($group['items'], 'value', 'label');
            }
        }
        return null;
    }

    public function testOverviewShowsTheLastJobAndTheJobsTabItsHistory(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2024', '2024-01-01');
        $jobs = $this->jobLog();
        $snapshotId = (int) $this->registry->activeSnapshot($this->sourceId())['id'];

        // Zdroj načtený ručně žádnou úlohu nemá.
        $detail = $this->detail(null, null, $jobs);
        $this->assertNull($this->lastJob($detail));
        $this->assertSame(['type' => 'empty', 'text' => 'Zdroj zatím nemá žádnou úlohu.'], $this->tab($detail, 'jobs'));

        // Hotové načtení z konzole.
        $done = $jobs->start(Job::KIND_FETCH, $this->sourceId(), Job::MODE_SNAPSHOT, Job::ORIGIN_CLI, osUser: 'jana', taken: true);
        $jobs->finish($done->id, Job::STATE_DONE, $snapshotId, 'complete');

        $detail = $this->detail(null, null, $jobs);
        $last = $this->lastJob($detail);
        $this->assertSame(['Úloha', 'Stav', 'Spustil', 'Začátek', 'Trvání', 'Výsledek'], array_keys((array) $last));
        $this->assertSame('Načtení snímku — celý snímek', $last['Úloha']);
        $this->assertSame('Hotovo', $last['Stav']);
        $this->assertSame('jana (konzole)', $last['Spustil']);
        $this->assertMatchesRegularExpression('/^\d+ s$/', $last['Trvání']);
        $this->assertMatchesRegularExpression('/^Snímek z \d{2}\.\d{2}\.\d{4} \d{2}:\d{2}, přílohy: kompletní$/', $last['Výsledek']);
        // Hotová úloha další krok nemění.
        $this->assertSame('Další krok: obnovit mapy', $this->block($this->tab($detail, 'overview'), 'notice')['title']);

        // Selhané načtení „jen příloh“ z aplikace: varování v dalším kroku s hláškou.
        $failed = $jobs->start(Job::KIND_FETCH, $this->sourceId(), Job::MODE_ATTACHMENTS, Job::ORIGIN_APP);
        $jobs->finish($failed->id, Job::STATE_FAILED, message: "The transport cannot run:\n- the source is not allowed", outputTail: 'tail');

        $detail = $this->detail(null, null, $jobs);
        $step = $this->block($this->tab($detail, 'overview'), 'notice');
        $this->assertSame(['warning', 'Další krok: načíst snímek znovu'], [$step['tone'], $step['title']]);
        $this->assertSame(
            'Poslední načtení snímku selhalo: The transport cannot run: - the source is not allowed Spusť znovu akci Načíst nový snímek.',
            $step['text'],
        );
        $last = $this->lastJob($detail);
        $this->assertSame('Načtení snímku — jen přílohy', $last['Úloha']);
        $this->assertSame('Selhala', $last['Stav']);
        $this->assertSame('neznámý uživatel', $last['Spustil']);
        $this->assertSame('The transport cannot run: - the source is not allowed', $last['Výsledek']);

        // Historie od nejnovější.
        $table = $this->tab($detail, 'jobs');
        $this->assertSame('table', $table['type']);
        $this->assertSame(['Začátek', 'Úloha', 'Stav', 'Spustil', 'Trvání', 'Výsledek'], array_column($table['columns'], 'label'));
        $this->assertSame(['Selhala', 'Hotovo'], array_column($table['rows'], 'state'));
        $this->assertSame(['neznámý uživatel', 'jana (konzole)'], array_column($table['rows'], 'who'));

        // Běžící úloha: informace s fází; výsledek ještě nemá.
        $running = $jobs->start(Job::KIND_FETCH, $this->sourceId(), Job::MODE_SNAPSHOT, Job::ORIGIN_CLI, osUser: 'jana', taken: true);
        $step = $this->block($this->tab($this->detail(null, null, $jobs), 'overview'), 'notice');
        $this->assertSame(['info', 'Běží úloha: Načtení snímku'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('(fáze: spouští se)', $step['text']);

        $jobs->phase($running->id, Job::PHASE_PACKAGE);
        $detail = $this->detail(null, null, $jobs);
        $this->assertStringContainsString('(fáze: balení a stahování balíku)', $this->block($this->tab($detail, 'overview'), 'notice')['text']);
        $last = $this->lastJob($detail);
        $this->assertSame('Běží — balení a stahování balíku', $last['Stav']);
        $this->assertArrayNotHasKey('Výsledek', $last);
        $this->assertSame('Běží — balení a stahování balíku', $this->tab($detail, 'jobs')['rows'][0]['state']);

        // Proces zmizel: po lhůtě je úloha přerušená a další krok to řekne.
        $detail = $this->detail(null, null, $this->jobLog('+1 hour'));
        $step = $this->block($this->tab($detail, 'overview'), 'notice');
        $this->assertSame(['warning', 'Další krok: načíst snímek znovu'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('bylo přerušeno', $step['text']);
        $last = $this->lastJob($detail);
        $this->assertSame('Přerušeno', $last['Stav']);
        $this->assertSame('Proces skončil dřív, než úlohu dokončil.', $last['Výsledek']);

        // Další úspěšné načtení varování odklidí.
        $jobs->finish($running->id, Job::STATE_DONE, $snapshotId, 'incomplete', 'Attachments are incomplete: missing 2, size mismatch 0.');
        $detail = $this->detail(null, null, $jobs);
        $this->assertSame('Další krok: obnovit mapy', $this->block($this->tab($detail, 'overview'), 'notice')['title']);
        $this->assertStringEndsWith('přílohy: neúplné — Attachments are incomplete: missing 2, size mismatch 0.', $this->lastJob($detail)['Výsledek']);
        $this->assertCount(3, $this->tab($detail, 'jobs')['rows']);
    }

    public function testRestartJobShowsInTheOverviewAndItsFailureIsTheNextStep(): void
    {
        // #185 D72, U8: úloha Začít znovu v Poslední úloze a v tabu Úlohy,
        // běžící úloha a nedokončené Začít znovu v dalším kroku.
        $this->loadSnapshot();
        $this->chooseYear('2024', '2024-01-01');
        $jobs = $this->jobLog();

        // Běží: další krok jmenuje druh úlohy a fázi.
        $running = $jobs->start(Job::KIND_RESTART, $this->sourceId(), Job::MODE_ALL, Job::ORIGIN_APP, user: 1);
        $jobs->phase($running->id, Job::PHASE_RESET);
        $detail = $this->detail(null, null, $jobs);
        $step = $this->block($this->tab($detail, 'overview'), 'notice');
        $this->assertSame(['info', 'Běží úloha: Začít znovu'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('(fáze: mazání dat)', $step['text']);
        $last = $this->lastJob($detail);
        $this->assertSame('Začít znovu', $last['Úloha'], 'režim `all` se nevypisuje');
        $this->assertSame('Běží — mazání dat', $last['Stav']);

        // Selhalo: zdroj dat může být neúplný — varování před vším ostatním.
        $jobs->finish($running->id, Job::STATE_FAILED, message: 'ds-upgrade failed after the data were deleted. The data source may be incomplete — run Start over again, or shpd-ds ds-upgrade.', outputTail: 'tail');
        $detail = $this->detail(null, null, $jobs);
        $step = $this->block($this->tab($detail, 'overview'), 'notice');
        $this->assertSame(['warning', 'Další krok: spustit Začít znovu ještě jednou'], [$step['tone'], $step['title']]);
        $this->assertSame('Začít znovu se nedokončilo — zdroj dat může být neúplný. Spusť akci znovu.', $step['text']);
        $this->assertStringStartsWith('ds-upgrade failed after the data were deleted.', $this->lastJob($detail)['Výsledek']);

        // Selhané načtení snímku mezitím varování o Začít znovu nepřebije.
        $fetch = $jobs->start(Job::KIND_FETCH, $this->sourceId(), Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 1);
        $jobs->finish($fetch->id, Job::STATE_FAILED, message: 'x');
        $step = $this->block($this->tab($this->detail(null, null, $jobs), 'overview'), 'notice');
        $this->assertSame('Další krok: spustit Začít znovu ještě jednou', $step['title']);

        // Přerušené Začít znovu (proces zmizel) je totéž.
        $second = $jobs->start(Job::KIND_RESTART, $this->sourceId(), Job::MODE_ALL, Job::ORIGIN_CLI, osUser: 'jana', taken: true);
        $detail = $this->detail(null, null, $this->jobLog('+1 hour'));
        $step = $this->block($this->tab($detail, 'overview'), 'notice');
        $this->assertSame(['warning', 'Další krok: spustit Začít znovu ještě jednou'], [$step['tone'], $step['title']]);
        $this->assertSame('Přerušeno', $this->lastJob($detail)['Stav']);

        // Hotové Začít znovu varování odklidí; výsledek je souhrn úlohy.
        $jobs->finish($second->id, Job::STATE_DONE, message: 'Dropped 142 table(s). Maps refreshed: 3 map(s), 0 new, 12 updated and 0 vanished entries.');
        $detail = $this->detail(null, null, $jobs);
        $step = $this->block($this->tab($detail, 'overview'), 'notice');
        $this->assertSame('Další krok: načíst snímek znovu', $step['title'], 'zbývá selhané načtení snímku');
        $last = $this->lastJob($detail);
        $this->assertSame('Začít znovu', $last['Úloha']);
        $this->assertSame('Hotovo — Dropped 142 table(s). Maps refreshed: 3 map(s), 0 new, 12 updated and 0 vanished entries.', $last['Výsledek']);
        $this->assertSame(
            ['Začít znovu', 'Načtení snímku — celý snímek', 'Začít znovu'],
            array_column($this->tab($detail, 'jobs')['rows'], 'job'),
        );
    }
}
