<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Ui\AreasViewer;
use Shipard\Module\Imports\Core\Ui\SourcesViewer;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Test\ImportConnector\TestTransport;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Detail zdroje převodu a viewer oblastí (#185 D40, D67, D100): detail
 * otevřeného zdroje odkazuje na stránku Převod dat a ukazuje evidenci —
 * souhrn, taby Roky a Mapy s počty ze syntetického snímku, Snímky a Úlohy;
 * nerozbije se bez snímku, bez konektoru ani při chybě konektoru. „Další
 * krok“ v jednotlivých stavech čte test ze stránky; viewer oblastí ukazuje
 * stav oblastí a plán převodu.
 */
class ImportOverviewTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const AC = 'accounts';
    private const FY = 'fiscalYears';
    private const USER = 7;

    use ConversionPageHarness;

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

    /**
     * @param array<string, mixed> $content
     * @return list<array<string, mixed>> všechny bloky daného typu
     */
    private function blocks(array $content, string $type): array
    {
        return array_values(array_filter(
            $content['type'] === 'composite' ? $content['blocks'] : [$content],
            static fn (array $block): bool => $block['type'] === $type,
        ));
    }

    /** Viewer oblastí nad konektorem testu — nový na každé čtení (stav plánu si pamatuje). */
    private function areasViewer(): AreasViewer
    {
        $viewer = new class ($this->db, AreaStore::TABLE, $this->connectors()) extends AreasViewer {
            public function __construct($db, string $table, private readonly ImportConnectors $registry)
            {
                parent::__construct($db, $table);
            }

            protected function connectors(): ImportConnectors
            {
                return $this->registry;
            }
        };
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        return $viewer;
    }

    /** Řádky oblastí zakládá provisioner při `ds-upgrade` — základ testů evidenci vyprázdnil. */
    private function ensureAreas(): void
    {
        (new AreaStore($this->db))->ensure(ConversionPlan::fromConfig($this->config));
    }

    private function setMode(string $areaId, AreaMode $mode): void
    {
        $this->areaModes()->change($areaId, $mode, self::USER);
    }

    /** Hotovo zápisem do evidence — pravidla zámku zkouší `AreaLocksTest`. */
    private function lockArea(string $areaId): void
    {
        (new AreaStore($this->db))->setLocked($areaId, true, self::USER);
    }

    /** @return array<string, mixed> hláška „Další krok“ stránky Převod dat */
    private function nextStep(?ImportConnectors $connectors = null, ?JobLog $jobs = null): array
    {
        return $this->pageNextStep($jobs, $connectors);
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

    // ── Detail a stránka Převod dat ────────────────────────────────────────

    public function testDetailPointsToTheConversionPage(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();

        // Otevřený zdroj: Přehled začíná odkazem na stránku a tlačítko ji otevře —
        // Další krok ani tab Kroky detail nemá (D100).
        $detail = $this->detail();
        $this->assertSame(['overview', 'years', 'maps', 'snapshots', 'jobs'], array_column($detail['tabs'], 'id'));
        $this->assertSame(
            [['type' => 'notice', 'tone' => 'info', 'text' => 'Převod řídí stránka Převod dat — je na ní další krok, kroky plánu a jejich oblasti.']],
            $this->blocks($this->tab($detail, 'overview'), 'notice'),
        );
        $this->assertSame(
            [['openConversion', 'Otevřít Převod dat', 'open_page', 'primary', ['pageId' => 'imports.core.conversion']]],
            array_map(static fn (array $action): array => [$action['id'], $action['label'], $action['kind'], $action['variant'], $action['target']], $detail['actions']),
        );
        $this->assertStringNotContainsString('Další krok', (string) json_encode($detail, JSON_UNESCAPED_UNICODE));
        // Co se má stát dál, říká stránka.
        $this->assertSame('Další krok: Úvodní nastavení — převzít ze zdroje', $this->nextStep()['title']);

        // Zamčený zdroj převod ukončil: detail je jen evidence.
        $this->lockSource($this->code);
        $detail = $this->detail();
        $this->assertSame([], $this->blocks($this->tab($detail, 'overview'), 'notice'));
        $this->assertSame([], $detail['actions'] ?? []);
        $this->assertSame(['overview', 'years', 'maps', 'snapshots', 'jobs'], array_column($detail['tabs'], 'id'));
    }

    // ── Oblasti ────────────────────────────────────────────────────────────

    /** Závislé záznamy a nálezy oblasti fiskálních roků (etapa 3b): stránka Převod dat a detail oblasti. */
    public function testFiscalYearsShowTheirMonthsAndFindings(): void
    {
        $this->loadSnapshot();
        // První rok 2022 má měsíce neúplné — konektor ho blokuje.
        $this->chooseYear('2022', '2022-01-01');
        $this->ensureAreas();
        $this->setMode(self::FY, AreaMode::Source);
        $this->refresher()->refresh($this->code);

        // Stránka: závislé měsíce se počítají do zápisů, nález je v řádku oblasti.
        $item = $this->pageItems('setup')[self::FY];
        $this->assertSame(
            ['Ze zdroje · K rozhodnutí: 0 • k zápisu: 36 • nálezy: 1', [['label' => 'K převedení', 'style' => 'edit']]],
            [$item['meta'], $item['badges']],
        );

        $detail = $this->areasViewer()->renderDetail((int) $this->area(self::FY)['id']);
        $notices = array_column($this->blocks($this->tab($detail, 'overview'), 'notice'), 'text');
        $this->assertContains('Oblast má nálezy (1), které Převést nevyřeší — dokud trvají, nejde označit Hotovo. Podívej se do plánu převodu.', $notices);
        $this->assertContains('O převodu roků rozhoduje první převáděný rok (akce Změnit výběr).', $notices);

        $plan = $this->tab($detail, 'plan');
        $groups = $this->block($plan, 'properties')['groups'];
        $summary = array_column($groups[0]['items'], 'value', 'label');
        $this->assertSame(['2', '1'], [$summary['Založit'], $summary['Blokováno']]);
        $this->assertSame('Fiskální měsíce', $groups[1]['title']);
        $this->assertSame(
            ['Závislé záznamy — založit' => '34', 'Závislé záznamy — aktualizovat' => '0', 'Závislé záznamy — chybí ve zdroji' => '0'],
            array_column($groups[1]['items'], 'value', 'label'),
        );
        $this->assertSame(
            ['Založit: 2', 'Závislé záznamy — založit: 34', 'Blokováno: 1'],
            array_column($this->blocks($plan, 'heading'), 'text'),
        );
        [, $months, $blocked] = $this->blocks($plan, 'table');
        // Závislý řádek se vypisuje u svého roku, s tabulkou a klíčem.
        $this->assertSame(['2023', 'Fiskální měsíce: ' . $this->prefix . '2023-O'], [$months['rows'][0]['key'], $months['rows'][0]['note']]);
        $this->assertSame(['2022', 'Měsíce roku jsou ve zdroji neúplné.'], [$blocked['rows'][0]['key'], $blocked['rows'][0]['note']]);

        // Seznam oblastí: nález je vidět i v řádku.
        $viewer = $this->areasViewer();
        $rows = array_map($viewer->renderRow(...), $viewer->selectRows(null, [], 0));
        $this->assertSame('K rozhodnutí: 0 • k zápisu: 36 • nálezy: 1', $rows[1]['t3']);
    }

    public function testAreasViewerShowsTheConversionPlanOfAnArea(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();
        $this->setMode(self::FY, AreaMode::Manual);
        $this->lockArea(self::FY);
        $this->setMode(self::AC, AreaMode::Source);

        // Seznam: oblasti v pořadí plánu, se způsobem, stavem a počty.
        $viewer = $this->areasViewer();
        $rows = array_map($viewer->renderRow(...), $viewer->selectRows(null, [], 0));
        $this->assertSame(['Parametry zdroje dat', 'Fiskální roky', 'Vlastní firma', 'Parametry osnovy', 'Účty', 'Saldokonta', 'Bankovní účty', 'Pokladny', 'Střediska', 'Osoby', 'Jednotky', 'Druhy položek', 'Daňové skupiny', 'Položky', 'Druhy míst', 'Místa', 'Druhy dokladů', 'Číselné řady', 'Registrace DPH', 'Doklady'], array_column($rows, 't1'));
        $this->assertSame(['Účetní rozvrh', 'Ze zdroje', 'K rozhodnutí'], array_column($rows[4]['t2'], 'text'));
        $this->assertSame('K rozhodnutí: 6 • k zápisu: 0 • nálezy: 0', $rows[4]['t3']);
        $this->assertSame(['done', 'done', 'done', 'done', 'edit', 'done', 'concept'], array_column(array_slice($rows, 0, 7), 'stateStyle'));
        $this->assertSame(['Střediska'], array_column(array_map($viewer->renderRow(...), $viewer->selectRows('střed', [], 0)), 't1'));
        $this->assertSame([], $viewer->selectRows(null, [], 1));
        $this->assertSame([], $viewer->getToolbarActions(null));

        // Detail: hlavička, stav a plán převodu — zatím jen položky k rozhodnutí.
        $accountsId = (int) $this->area(self::AC)['id'];
        $detail = $this->areasViewer()->renderDetail($accountsId);
        $this->assertSame(['Účty', 'Účetní rozvrh'], [$detail['title'], $detail['subtitle']]);
        $this->assertSame([['label' => 'K rozhodnutí', 'style' => 'edit']], $detail['badges']);
        $this->assertSame(['overview', 'plan'], array_column($detail['tabs'], 'id'));
        $plan = $this->tab($detail, 'plan');
        // Pod plánem mapy je, co oblast dostane mimo ni: systémové účty a parametr způsobu (D84).
        $this->assertSame(
            ['K rozhodnutí: 6', 'Výchozí data Shipardu', 'Parametry, které nastavuje způsob oblasti'],
            array_column($this->blocks($plan, 'heading'), 'text'),
        );
        $this->assertCount(6, $this->block($plan, 'table')['rows']);
        // Rozhoduje se v položkách mapy oblasti — první akce ukáže jen ty, které čekají (D91).
        $mapFilter = ['map' => (string) (int) $this->map(self::AC)['id']];
        $this->assertSame(
            [
                ['decideEntries', ['viewerId' => 'imports.core.mapEntries', 'filters' => $mapFilter]],
                ['openEntries', ['viewerId' => 'imports.core.mapEntries', 'filters' => $mapFilter]],
            ],
            array_map(static fn (array $action): array => [$action['id'], $action['target']], $detail['actions']),
        );

        // Po rozhodnutí: co Převést založí, a konflikt slovy — klíč, který v cíli drží cizí záznam.
        foreach ($this->entries(self::AC) as $key => $entry) {
            $this->store->updateEntry((int) $entry['id'], in_array($key, ['395', '799'], true)
                ? ['state' => 'approved', 'action' => 'skip', 'proposed_by' => 'user']
                : ['state' => 'approved']);
        }
        $this->targetAccount($this->account('501'));
        $detail = $this->areasViewer()->renderDetail($accountsId);
        $this->assertSame([['label' => 'K převedení', 'style' => 'edit']], $detail['badges']);
        $plan = $this->tab($detail, 'plan');
        $this->assertSame(
            ['Založit: 3', 'Konflikty: 1', 'Výchozí data Shipardu', 'Parametry, které nastavuje způsob oblasti'],
            array_column($this->blocks($plan, 'heading'), 'text'),
        );
        [$create, $conflict] = $this->blocks($plan, 'table');
        $this->assertSame(
            [$this->account('221'), $this->account('321'), $this->account('518')],
            array_column($create['rows'], 'key'),
        );
        $this->assertSame($this->account('501'), $conflict['rows'][0]['key']);
        $this->assertSame(
            'Klíč ' . $this->account('501') . ' už ve zdroji dat drží jiný záznam, nebo ho zakládá jiná položka mapy. Akce Vyřešit konflikt u položky nabídne, co s tím.',
            $conflict['rows'][0]['note'],
        );
        $summary = array_column($this->block($plan, 'properties')['groups'][0]['items'], 'value', 'label');
        $this->assertSame(['0', '3', '1'], [$summary['K rozhodnutí'], $summary['Založit'], $summary['Konflikty']]);

        // Oblast kroku, který čeká na předchozí, to řekne; ručně plněná oblast plán nemá.
        $waiting = $this->areasViewer()->renderDetail((int) $this->area(self::CC)['id']);
        $this->assertStringContainsString('Krok Číselníky čeká na předchozí kroky', (string) json_encode($waiting, JSON_UNESCAPED_UNICODE));
        $manual = $this->areasViewer()->renderDetail((int) $this->area(self::FY)['id']);
        $this->assertSame(['overview'], array_column($manual['tabs'], 'id'));
        $this->assertSame([['label' => 'Hotovo', 'style' => 'done']], $manual['badges']);
        $this->assertSame(['openEntries'], array_column($manual['actions'] ?? [], 'id'));
    }

    public function testLockedAreaWithNewValuesIsPointedOut(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();
        $this->setMode(self::FY, AreaMode::Manual);
        $this->lockArea(self::FY);
        $this->setMode(self::AC, AreaMode::Source);
        $this->updateEntries(self::AC, ['state' => 'approved', 'action' => 'skip', 'proposed_by' => 'user']);
        $this->lockArea(self::AC);
        $this->assertStringNotContainsString('nové hodnoty', (string) json_encode($this->buildPage(), JSON_UNESCAPED_UNICODE));

        // Nový snímek přinesl hodnotu, o které nikdo nerozhodl: oblast zůstává hotová, stránka na ni upozorní.
        $this->store->updateEntry((int) $this->entries(self::AC)['501']['id'], ['state' => 'proposed', 'action' => 'create', 'proposed_by' => 'create']);
        $text = 'Snímek přinesl do oblasti Účty, která je označená jako hotová, nové hodnoty (1) — odemkni oblast a rozhodni je.';
        $this->assertContains($text, $this->pageNotices());
        // Řádek stránky (#225 D16): místo „Hotovo“ říká, že oblast potřebuje dorozhodnout, a nabídne odemčení.
        $item = $this->pageItems('chart')[self::AC];
        $this->assertSame([['label' => 'Potřebuje dorozhodnout', 'style' => 'warning']], $item['badges']);
        $this->assertStringStartsWith('Bylo hotovo · ', (string) $item['meta']);
        $this->assertSame(
            ['imports.core.unlock', 'Odemknout a rozhodnout', 'primary'],
            [$item['action']['id'] ?? null, $item['action']['label'] ?? null, $item['action']['variant'] ?? null],
        );

        $viewer = $this->areasViewer();
        $row = array_map($viewer->renderRow(...), $viewer->selectRows('účty', [], 0))[0];
        $this->assertContains('nové hodnoty: 1', array_column($row['t2'], 'text'));
        $area = $this->areasViewer()->renderDetail((int) $this->area(self::AC)['id']);
        $this->assertSame([['label' => 'Hotovo', 'style' => 'done']], $area['badges']);
        $this->assertContains($text, array_column($this->blocks($this->tab($area, 'overview'), 'notice'), 'text'));
    }

    /**
     * Hotovou oblast otevřela změna výběru (#225 D14): dokud není hotové, co
     * přibylo, říká stránka pravý důvod jednou hláškou — ne „snímek přinesl“.
     */
    public function testValuesToDecideAfterAScopeChangeAreNotBlamedOnTheSnapshot(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();
        $this->setMode(self::FY, AreaMode::Manual);
        $this->lockArea(self::FY);
        $this->setMode(self::AC, AreaMode::Source);
        $this->updateEntries(self::AC, ['state' => 'approved', 'action' => 'skip', 'proposed_by' => 'user']);
        $this->lockArea(self::AC);
        $this->store->updateEntry((int) $this->entries(self::AC)['501']['id'], ['state' => 'proposed', 'action' => 'create', 'proposed_by' => 'create']);
        $snapshot = 'Snímek přinesl do oblasti Účty, která je označená jako hotová, nové hodnoty (1) — odemkni oblast a rozhodni je.';
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $notices = fn (): array => array_column(array_slice($this->buildPage()['notices'], 1), 'tone', 'text');
        $detail = fn (): array => array_column($this->blocks($this->tab($this->areasViewer()->renderDetail((int) $this->area(self::AC)['id']), 'overview'), 'notice'), 'text');

        // Přibyly Doklady a s nimi fiskální roky (podklad, už hotový): jmenují se jen volby a doplňky.
        $this->registry->setScopeAdded($sourceId, ['documents', self::FY]);
        $added = 'Přibyly: Doklady. U hotových oblastí je potřeba dorozhodnout: Účty (1).';
        $this->assertSame('info', $notices()[$added] ?? null);
        $this->assertArrayNotHasKey($snapshot, $notices());
        $this->assertContains(
            'Rozsah převodu se rozšířil (Doklady), proto má oblast Účty, která je označená jako hotová, hodnoty k rozhodnutí (1) — odemkni oblast a rozhodni je.',
            $detail(),
        );
        $this->assertNotContains($snapshot, $detail());

        // Co bylo převedené před změnou, zůstává — stránka to řekne.
        $this->db->updateWhere(AreaStore::TABLE, ['mode' => 'source', 'converted_at' => new \DateTimeImmutable('2026-01-01 10:00:00')], '[area] IN %in', ['persons', 'items']);
        // (Sdílený zdroj dat může mít Osoby a Položky hotové — pak se k dorozhodnutí řadí za Účty.)
        $this->assertStringStartsWith(
            'Přibyly: Doklady. Převedené osoby a položky zůstávají. U hotových oblastí je potřeba dorozhodnout: Účty (1)',
            (string) array_key_first($notices()),
        );
        $this->assertCount(1, $notices());

        // Hotová oblast ze seznamu vypadne; zbyde-li jen hotový podklad, platí zase text o snímku.
        $this->registry->dropScopeAdded('documents');
        $this->assertSame('warning', $notices()[$snapshot] ?? null);
        $this->assertContains($snapshot, $detail());
        // Nový snímek bez změny výběru má dál svůj text.
        $this->registry->setScopeAdded($sourceId, []);
        $this->assertNull($this->sourceRow($this->code)['scope_added'] ?? null);
        $this->assertArrayHasKey($snapshot, $notices());
    }

    public function testDoneAreasToConvertAreAdvised(): void
    {
        // Po Přestavět z rozhodnutí: rozhodnutí oblastí zůstala zamčená, cíl je prázdný (#185 D72).
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();
        $this->setMode(self::FY, AreaMode::Manual);
        $this->lockArea(self::FY);
        $this->setMode(self::AC, AreaMode::Source);
        $this->updateEntries(self::AC, ['state' => 'approved']);
        $this->lockArea(self::AC);

        // Jedna taková oblast: Převést u ní.
        $step = $this->nextStep();
        $this->assertSame(['info', 'Další krok: Účetní rozvrh — Účty: Převést'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('Oblast je označená jako hotová, ale její záznamy neodpovídají rozhodnutím.', $step['text']);

        // Viewer oblastí: stav varuje v seznamu i v detailu.
        $viewer = $this->areasViewer();
        $row = array_map($viewer->renderRow(...), $viewer->selectRows('účty', [], 0))[0];
        $this->assertContains(['text' => 'Hotovo, k převedení', 'class' => 'warning'], $row['t2']);
        $area = $this->areasViewer()->renderDetail((int) $this->area(self::AC)['id']);
        $this->assertSame([['label' => 'Hotovo, k převedení', 'style' => 'edit']], $area['badges']);
        $toConvert = 'Oblast je označená jako hotová, ale její záznamy neodpovídají rozhodnutím — spusť Převést. Rozhodnutí zůstávají zamčená.';
        $this->assertContains($toConvert, array_column($this->blocks($this->tab($area, 'overview'), 'notice'), 'text'));

        // Řádek lidí na místě převáděného účtu: Převést konflikt nevyřeší, oblast to řekne.
        $this->targetAccount($this->account('501'));
        $area = $this->areasViewer()->renderDetail((int) $this->area(self::AC)['id']);
        $notices = array_column($this->blocks($this->tab($area, 'overview'), 'notice'), 'text');
        $this->assertNotContains($toConvert, $notices);
        $this->assertContains('Oblast je označená jako hotová, ale její záznamy neodpovídají rozhodnutím a konflikty (1) Převést nevyřeší — odemkni oblast a změň rozhodnutí.', $notices);

        // Víc takových oblastí — i v kroku, který na převod předchozího čeká: Převést vše.
        $this->setMode(self::BA, AreaMode::Source);
        $this->updateEntries(self::BA, ['state' => 'approved', 'action' => 'create', 'proposed_by' => 'user']);
        $this->lockArea(self::BA);
        $step = $this->nextStep();
        $this->assertSame(['info', 'Další krok: Převést vše (oblastí: 2)'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('Spusť akci Převést vše', $step['text']);

        // Neaktuální mapa zamčené oblasti má přednost: nejdřív Obnovit mapy, a oblast to říká také.
        $this->db->updateWhere(MapStore::MAPS, ['refreshed_at' => new \DateTimeImmutable('2000-01-01 00:00:00')], '[source] = %i', $this->sourceId());
        $this->assertSame('Další krok: obnovit mapy', $this->nextStep()['title']);
        $area = $this->areasViewer()->renderDetail((int) $this->area(self::AC)['id']);
        $this->assertSame([['label' => 'Neaktuální mapa', 'style' => 'cancelled']], $area['badges']);
        $this->assertCount(1, array_filter(
            array_column($this->blocks($this->tab($area, 'overview'), 'notice'), 'text'),
            static fn (string $text): bool => str_contains($text, 'obnov mapy zdroje'),
        ));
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
        $step = $this->nextStep(new ImportConnectors());
        $this->assertSame(['warning', 'Další krok: načíst snímek'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('shpd-ds raw-load', $step['text']);
        // Bez snímku detail drží: taby jsou všechny, Roky a Mapy řeknou proč jsou prázdné.
        $detail = $this->detail(new ImportConnectors());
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
        $this->assertNotSame([], $this->block($this->tab($detail, 'overview'), 'properties')['groups']);
        $this->assertSame('table', $this->tab($detail, 'snapshots')['type']);
        $this->assertStringContainsString('fiscal years table is missing', (string) file_get_contents($this->dsPath . '/shipard.log'));
    }

    public function testSnapshotsTabShowsTheConfigFilesOfTheSource(): void
    {
        $this->loadSnapshot();
        $snapshots = $this->tab($this->detail(), 'snapshots');
        $this->assertContains('config', array_column($snapshots['columns'], 'id'));
        $this->assertSame('', $snapshots['rows'][0]['config'], 'profil žádné soubory nejmenoval');

        $this->loadSnapshot(configFiles: ['config/options.json' => '{}', 'config/more.json' => '{}']);
        $detail = $this->detail();
        $this->assertSame('2', $this->tab($detail, 'snapshots')['rows'][0]['config']);
        $this->assertStringContainsString('"label":"Konfigurační soubory","value":"2"', (string) json_encode($this->tab($detail, 'overview'), JSON_UNESCAPED_UNICODE));

        $this->loadSnapshot(configFiles: ['config/options.json' => '{}', 'config/gone.json' => null]);
        $this->assertSame('1 · chybí: config/gone.json', $this->tab($this->detail(), 'snapshots')['rows'][0]['config'], 'starší balík bez důvodu');

        // U chybějícího souboru důvod: na zdroji není / zdroj neposkytuje.
        $this->loadSnapshot(
            configFiles: ['config/options.json' => '{}', 'config/gone.json' => null, 'config/config.json' => null],
            configReasons: ['config/gone.json' => 'absent', 'config/config.json' => 'notProvided'],
        );
        $this->assertSame(
            '1 · na zdroji není: config/gone.json · zdroj neposkytuje: config/config.json',
            $this->tab($this->detail(), 'snapshots')['rows'][0]['config'],
        );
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
        $this->assertSame(['18', '152'], [$groups['Snímek']['Tabulek'], $groups['Snímek']['Řádků']]);
        $this->assertSame('Nebylo co mazat', $groups['Tajemství']['Vymazání']);
        $this->assertSame('testSystem', $groups['Konektor']['Druh zdroje']);
        // První rok názvem z konektoru, ne klíčem.
        $this->assertSame('Rok 2023', $groups['Období']['První převáděný rok']);
        $this->assertStringStartsWith('01.01.2023 → ', $groups['Období']['Převáděné období']);
        $this->assertSame('11', $groups['Mapy']['Map']);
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
     * Skupina Přenos z Přehledu a hláška „Další krok“ stránky nad
     * konfigurací s danou sekcí `importSources`.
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

        $dsConfig = new DataSourceConfig($this->dsPath);
        $overview = $this->tab($this->detail(null, $dsConfig), 'overview');
        foreach ($this->block($overview, 'properties')['groups'] as $group) {
            if ($group['title'] === 'Přenos') {
                return [array_column($group['items'], 'value', 'label'), $this->pageNextStep(dsConfig: $dsConfig)];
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
        // Spárovaný zdroj se načítá akcí, ne z konzole (D57).
        $this->assertSame('Zdroj nemá aktivní snímek. Spusť akci Načíst nový snímek.', $step['text']);
        $main = $this->buildPage(dsConfig: new DataSourceConfig($this->dsPath))['actions'][0];
        $this->assertSame(['imports.core.fetchSnapshot', 'primary'], [$main['id'], $main['variant']]);

        // Párování, které nejde použít (přenos nastavení odmítne), je vidět —
        // akce se nenabízí a důvod vypíše příkaz správce serveru.
        [$transfer, $step] = $this->transferOf(['transport' => TestTransport::TYPE, 'remote' => 'OLD']);
        $this->assertSame(
            ['Druh přenosu' => TestTransport::TYPE, 'Vzdálený server' => 'OLD', 'Párování' => 'nejde použít — proč, vypíše shpd-ds raw-source list'],
            $transfer,
        );
        $this->assertStringContainsString('jeho napojení nejde použít (proč, vypíše shpd-ds raw-source list)', $step['text']);
        $this->assertStringNotContainsString('Načíst nový snímek', $step['text']);

        // Položka bez platného tvaru.
        [$transfer] = $this->transferOf(['remote' => 'old']);
        $this->assertSame('neplatná položka v config/main.json', $transfer['Druh přenosu']);
        $this->assertSame('nejde použít — proč, vypíše shpd-ds raw-source list', $transfer['Párování']);

        // Bez párování zůstává ruční načtení; napojení nastavuje správce serveru (D54).
        $text = $this->nextStep()['text'];
        $this->assertStringContainsString('Napojení nastavuje správce serveru (shpd-ds raw-source set)', $text);
        $this->assertStringContainsString('ručně příkazem shpd-ds raw-load', $text);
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
        $this->assertSame('Další krok: obnovit mapy', $this->nextStep(null, $jobs)['title']);

        // Selhané načtení „jen příloh“ z aplikace: varování v dalším kroku s hláškou.
        $failed = $jobs->start(Job::KIND_FETCH, $this->sourceId(), Job::MODE_ATTACHMENTS, Job::ORIGIN_APP);
        $jobs->finish($failed->id, Job::STATE_FAILED, message: "The transport cannot run:\n- the source is not allowed", outputTail: 'tail');

        $detail = $this->detail(null, null, $jobs);
        $step = $this->nextStep(null, $jobs);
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
        $step = $this->nextStep(null, $jobs);
        $this->assertSame(['info', 'Běží úloha: Načtení snímku'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('(fáze: spouští se)', $step['text']);

        $jobs->phase($running->id, Job::PHASE_PACKAGE);
        $detail = $this->detail(null, null, $jobs);
        $this->assertStringContainsString('(fáze: balení a stahování balíku)', $this->nextStep(null, $jobs)['text']);
        $last = $this->lastJob($detail);
        $this->assertSame('Běží — balení a stahování balíku', $last['Stav']);
        $this->assertArrayNotHasKey('Výsledek', $last);
        $this->assertSame('Běží — balení a stahování balíku', $this->tab($detail, 'jobs')['rows'][0]['state']);

        // Proces zmizel: po lhůtě je úloha přerušená a další krok to řekne.
        $detail = $this->detail(null, null, $this->jobLog('+1 hour'));
        $step = $this->nextStep(null, $this->jobLog('+1 hour'));
        $this->assertSame(['warning', 'Další krok: načíst snímek znovu'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('bylo přerušeno', $step['text']);
        $last = $this->lastJob($detail);
        $this->assertSame('Přerušeno', $last['Stav']);
        $this->assertSame('Proces skončil dřív, než úlohu dokončil.', $last['Výsledek']);

        // Další úspěšné načtení varování odklidí.
        $jobs->finish($running->id, Job::STATE_DONE, $snapshotId, 'incomplete', 'Attachments are incomplete: missing 2, size mismatch 0.');
        $detail = $this->detail(null, null, $jobs);
        $this->assertSame('Další krok: obnovit mapy', $this->nextStep(null, $jobs)['title']);
        $this->assertStringEndsWith('přílohy: neúplné — Attachments are incomplete: missing 2, size mismatch 0.', $this->lastJob($detail)['Výsledek']);
        $this->assertCount(3, $this->tab($detail, 'jobs')['rows']);
    }

    public function testRebuildJobShowsInTheOverviewAndItsFailureIsTheNextStep(): void
    {
        // #185 D72, U8, #196 D146: úloha Přestavět z rozhodnutí v Poslední úloze a v tabu
        // Úlohy, běžící úloha a nedokončená přestavba v dalším kroku stránky.
        $this->loadSnapshot();
        $this->chooseYear('2024', '2024-01-01');
        $jobs = $this->jobLog();

        // Běží: další krok jmenuje druh úlohy a fázi.
        $running = $jobs->start(Job::KIND_REBUILD, $this->sourceId(), Job::MODE_ALL, Job::ORIGIN_APP, user: 1);
        $jobs->phase($running->id, Job::PHASE_RESET);
        $detail = $this->detail(null, null, $jobs);
        $step = $this->nextStep(null, $jobs);
        $this->assertSame(['info', 'Běží úloha: Přestavba z rozhodnutí'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('(fáze: mazání dat)', $step['text']);
        $last = $this->lastJob($detail);
        $this->assertSame('Přestavba z rozhodnutí', $last['Úloha'], 'režim `all` se nevypisuje');
        $this->assertSame('Běží — mazání dat', $last['Stav']);

        // Selhalo: zdroj dat může být neúplný — varování před vším ostatním.
        $jobs->finish($running->id, Job::STATE_FAILED, message: 'ds-upgrade failed after the data were deleted. The data source may be incomplete — run Rebuild from decisions again, or shpd-ds ds-upgrade.', outputTail: 'tail');
        $detail = $this->detail(null, null, $jobs);
        $step = $this->nextStep(null, $jobs);
        $this->assertSame(['warning', 'Další krok: spustit Přestavět z rozhodnutí ještě jednou'], [$step['tone'], $step['title']]);
        $this->assertSame('Přestavět z rozhodnutí se nedokončilo — zdroj dat může být neúplný. Spusť akci Přestavět z rozhodnutí ještě jednou.', $step['text']);
        $this->assertStringStartsWith('ds-upgrade failed after the data were deleted.', $this->lastJob($detail)['Výsledek']);

        // Selhané načtení snímku mezitím varování o přestavbě nepřebije.
        $fetch = $jobs->start(Job::KIND_FETCH, $this->sourceId(), Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 1);
        $jobs->finish($fetch->id, Job::STATE_FAILED, message: 'x');
        $this->assertSame('Další krok: spustit Přestavět z rozhodnutí ještě jednou', $this->nextStep(null, $jobs)['title']);

        // Přerušená přestavba (proces zmizel) je totéž.
        $second = $jobs->start(Job::KIND_REBUILD, $this->sourceId(), Job::MODE_ALL, Job::ORIGIN_CLI, osUser: 'jana', taken: true);
        $detail = $this->detail(null, null, $this->jobLog('+1 hour'));
        $step = $this->nextStep(null, $this->jobLog('+1 hour'));
        $this->assertSame(['warning', 'Další krok: spustit Přestavět z rozhodnutí ještě jednou'], [$step['tone'], $step['title']]);
        $this->assertSame('Přerušeno', $this->lastJob($detail)['Stav']);

        // Hotová přestavba varování odklidí; výsledek je souhrn úlohy.
        $jobs->finish($second->id, Job::STATE_DONE, message: 'Dropped 142 table(s). Maps refreshed: 3 map(s), 0 new, 12 updated and 0 vanished entries.');
        $detail = $this->detail(null, null, $jobs);
        $this->assertSame('Další krok: načíst snímek znovu', $this->nextStep(null, $jobs)['title'], 'zbývá selhané načtení snímku');
        $last = $this->lastJob($detail);
        $this->assertSame('Přestavba z rozhodnutí', $last['Úloha']);
        $this->assertSame('Hotovo — Dropped 142 table(s). Maps refreshed: 3 map(s), 0 new, 12 updated and 0 vanished entries.', $last['Výsledek']);
        $this->assertSame(
            ['Přestavba z rozhodnutí', 'Načtení snímku — celý snímek', 'Přestavba z rozhodnutí'],
            array_column($this->tab($detail, 'jobs')['rows'], 'job'),
        );
    }

    public function testStartOverJobShowsInTheOverviewAndItsFailureIsTheNextStep(): void
    {
        // #196 D146: úloha Začít od začátku v Poslední úloze, běžící v dalším
        // kroku s fází zahození; z přestavby a Začít od začátku rozhoduje
        // o varování ta, která běžela naposled.
        $this->loadSnapshot();
        $this->chooseYear('2024', '2024-01-01');
        $jobs = $this->jobLog();

        $running = $jobs->start(Job::KIND_START_OVER, $this->sourceId(), Job::MODE_ALL, Job::ORIGIN_APP, user: 1);
        $jobs->phase($running->id, Job::PHASE_DISCARD);
        $detail = $this->detail(null, null, $jobs);
        $step = $this->nextStep(null, $jobs);
        $this->assertSame(['info', 'Běží úloha: Začít od začátku'], [$step['tone'], $step['title']]);
        $this->assertStringContainsString('(fáze: zahození rozhodnutí)', $step['text']);
        $last = $this->lastJob($detail);
        $this->assertSame(['Začít od začátku', 'Běží — zahození rozhodnutí'], [$last['Úloha'], $last['Stav']]);

        // Selhalo: zdroj dat může být neúplný — varování před vším ostatním.
        $jobs->finish($running->id, Job::STATE_FAILED, message: 'ds-upgrade failed after the data were deleted. The data source may be incomplete — run Start from the beginning again, or shpd-ds ds-upgrade.', outputTail: 'tail');
        $step = $this->nextStep(null, $jobs);
        $this->assertSame(['warning', 'Další krok: spustit Začít od začátku ještě jednou'], [$step['tone'], $step['title']]);
        $this->assertSame('Začít od začátku se nedokončilo — zdroj dat může být neúplný. Spusť akci Začít od začátku ještě jednou.', $step['text']);

        // Pozdější selhaná přestavba varování o Začít od začátku nahradí — rozhoduje poslední z obou.
        $rebuild = $jobs->start(Job::KIND_REBUILD, $this->sourceId(), Job::MODE_ALL, Job::ORIGIN_APP, user: 1);
        $jobs->finish($rebuild->id, Job::STATE_FAILED, message: 'x');
        $this->assertSame('Další krok: spustit Přestavět z rozhodnutí ještě jednou', $this->nextStep(null, $jobs)['title']);

        // Hotové Začít od začátku odklidí i dřívější selhanou přestavbu; bez prvního roku je další krok Úvodní nastavení.
        $second = $jobs->start(Job::KIND_START_OVER, $this->sourceId(), Job::MODE_ALL, Job::ORIGIN_CLI, osUser: 'jana', taken: true);
        $jobs->finish($second->id, Job::STATE_DONE, message: 'Discarded: 3 map(s) with 12 entries (0 AI proposals), 9 area(s) reset, first year cleared, 2 setting(s) cleared. Dropped 142 table(s).');
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => null, 'convert_from' => null], '[id] = %i', $this->sourceId());
        $detail = $this->detail(null, null, $jobs);
        $this->assertSame('Další krok: vyber, co chceš převést', $this->nextStep(null, $jobs)['title']);
        $last = $this->lastJob($detail);
        $this->assertSame('Začít od začátku', $last['Úloha']);
        $this->assertStringStartsWith('Hotovo — Discarded: 3 map(s)', $last['Výsledek']);
        $this->assertSame(
            ['Začít od začátku', 'Přestavba z rozhodnutí', 'Začít od začátku'],
            array_column($this->tab($detail, 'jobs')['rows'], 'job'),
        );
    }
}
