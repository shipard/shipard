<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Module\Imports\Core\Actions\AreaModeAction;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\AreaModeProposal;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\AreasViewer;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithAreaModes;
use Shipard\Module\Test\ImportConnector\WithoutMaps;

/**
 * Návrh způsobu volitelné oblasti (#185 D82): celá obnova map ho uloží do
 * evidence oblastí, dialog Způsob ho nabídne jako výchozí hodnotu a detail
 * oblasti ho ukáže. Způsob oblasti se podle něj sám nikdy nezmění.
 */
class AreaModeProposalTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const USER = 7;

    /** Doklady roku 2024 bez střediska — od roku 2024 se střediska nepoužívají. */
    private const NO_COST_CENTERS_IN_2024 = [
        "(7,'2024-01-15',1,2,4000.00," => "(7,'2024-01-15',NULL,2,4000.00,",
        "(8,'2024-04-01',2,1,125.25," => "(8,'2024-04-01',NULL,1,125.25,",
    ];

    private ConfigRuntime $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    private function chooseYear(string $year): void
    {
        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => $year, 'convert_from' => $year . '-01-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
    }

    /** @return array{0: ?string, 1: ?string} navržený způsob a důvod v evidenci */
    private function proposal(string $areaId): array
    {
        $row = $this->area($areaId);
        return [$row['proposed_mode'] ?? null, $row['proposed_reason'] ?? null];
    }

    private function connectorsWith(mixed ...$proposals): ImportConnectors
    {
        return new ImportConnectors([TestSystemConnector::KIND => new WithAreaModes(array_values($proposals))]);
    }

    /** @return array<string, mixed> dialog akce Způsob u oblasti */
    private function dialog(string $areaId): array
    {
        $action = new class ($this->connectors(), ConversionPlan::fromConfig($this->config)) extends AreaModeAction {
            use TestSystemActionWiring;
        };
        $context = new RecordActionContext(AreaStore::TABLE, $this->db, $this->config, $this->dsConfig, 'cs', userId: self::USER, isAdmin: true);
        return $action->describe(AreaStore::TABLE, (array) $this->area($areaId), $context)->toArray()['dialog'];
    }

    private function changeMode(string $areaId, string $mode): void
    {
        $action = new class ($this->connectors(), ConversionPlan::fromConfig($this->config)) extends AreaModeAction {
            use TestSystemActionWiring;
        };
        $context = new RecordActionContext(AreaStore::TABLE, $this->db, $this->config, $this->dsConfig, 'cs', userId: self::USER, isAdmin: true, tables: $this->tables);
        $action->execute(AreaStore::TABLE, (array) $this->area($areaId), new RecordActionInput([AreaModeAction::FIELD_MODE => $mode]), $context);
    }

    /** @return list<string> texty upozornění v Přehledu detailu oblasti */
    private function notices(string $areaId): array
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
        $detail = $viewer->renderDetail((int) $this->area($areaId)['id']);
        $content = $detail['tabs'][0]['content'];
        $texts = [];
        foreach ($content['type'] === 'composite' ? $content['blocks'] : [$content] as $block) {
            if ($block['type'] === 'notice') {
                $texts[] = (string) $block['text'];
            }
        }
        return $texts;
    }

    // ── Obnova map ─────────────────────────────────────────────────────────

    public function testWholeRefreshStoresTheProposalOfTheSource(): void
    {
        $this->loadSnapshot(replace: self::NO_COST_CENTERS_IN_2024);
        $this->chooseYear('2023');

        // Střediska nesou v období od roku 2023 tři doklady.
        $result = $this->refresher()->refresh($this->code);
        $this->assertSame(1, $result->areaModeProposals);
        $this->assertSame(1, $result->toArray()['areaModeProposals']);
        $this->assertSame(['source', 'Doklady se střediskem v převáděném období: 3.'], $this->proposal(self::CC));
        // Návrh není rozhodnutí: oblast je dál nerozhodnutá a mapa má politiku konektoru.
        $this->assertSame('undecided', (string) $this->area(self::CC)['mode']);
        $this->assertSame('block', (string) $this->map(self::CC)['policy']);
        // Oblast, kterou konektor nenavrhl, návrh nemá.
        $this->assertSame([null, null], $this->proposal(self::BA));

        // Od roku 2024 se střediska nepoužívají — návrh se s obdobím mění.
        $this->chooseYear('2024');
        $this->refresher()->refresh($this->code);
        $this->assertSame(['skip', TestSystemConnector::COST_CENTERS_UNUSED], $this->proposal(self::CC));
        $this->assertSame('undecided', (string) $this->area(self::CC)['mode']);

        // Obnova jedné mapy návrhy nepočítá ani nemaže.
        $this->chooseYear('2023');
        $result = $this->refresher()->refresh($this->code, self::CC);
        $this->assertNull($result->areaModeProposals);
        $this->assertArrayNotHasKey('areaModeProposals', $result->toArray());
        $this->assertSame('skip', $this->proposal(self::CC)[0]);

        // Druhá celá obnova beze změny řádek evidence nepřepisuje.
        $this->refresher()->refresh($this->code);
        $updated = $this->area(self::CC)['updated'];
        $this->db->updateWhere(AreaStore::TABLE, ['updated' => '2020-01-01 00:00:00'], '[area] = %s', self::CC);
        $this->refresher()->refresh($this->code);
        $this->assertNotEquals($updated, $this->area(self::CC)['updated']);
        $this->assertSame('source', $this->proposal(self::CC)[0]);
    }

    public function testConnectorWithoutTheInterfaceClearsTheProposals(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $this->assertSame('source', $this->proposal(self::CC)[0]);

        // Dekorátor má tytéž mapy, ale způsob navrhovat neumí.
        $plain = new ImportConnectors([TestSystemConnector::KIND => new WithoutMaps()]);
        $result = $this->refresher($plain)->refresh($this->code);

        $this->assertSame(0, $result->areaModeProposals);
        $this->assertSame([null, null], $this->proposal(self::CC));
    }

    public function testProposalAgainstTheRulesFailsTheRefresh(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $before = $this->proposal(self::CC);
        $refreshedAt = $this->map(self::CC)['refreshed_at'];
        $this->db->updateWhere('imports_core_maps', ['refreshed_at' => null], '[id] = %i', (int) $this->map(self::CC)['id']);

        // Fiskální roky nejsou volitelná oblast — konektor nemá co navrhovat.
        $broken = $this->connectorsWith(new AreaModeProposal('fiscalYears', AreaMode::Skip, 'Roky nejsou potřeba.'));
        try {
            $this->refresher($broken)->refresh($this->code);
            $this->fail('Návrh proti pravidlům měl obnovu ukončit.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString("proposed mode of the area 'fiscalYears', which is not optional", $e->getMessage());
        }
        // Nic se nezapsalo — ani návrhy, ani mapy.
        $this->assertNotNull($refreshedAt);
        $this->assertSame($before, $this->proposal(self::CC));
        $this->assertNull($this->map(self::CC)['refreshed_at']);
        $this->assertSame([null, null], $this->proposal('fiscalYears'));
    }

    // ── Dialog Způsob a detail oblasti ─────────────────────────────────────

    public function testModeDialogOffersTheProposalAndChoosingAnotherModeKeepsIt(): void
    {
        $this->loadSnapshot(replace: self::NO_COST_CENTERS_IN_2024);
        $this->chooseYear('2024');
        $this->refresher()->refresh($this->code);
        (new AreaStore($this->db))->ensure(ConversionPlan::fromConfig($this->config));
        $proposed = 'Zdroj navrhuje: Nepřevádí se — ' . TestSystemConnector::COST_CENTERS_UNUSED;

        // Nerozhodnutá oblast: návrh je výchozí hodnota a pod výběrem je důvod.
        $dialog = $this->dialog(self::CC);
        $this->assertSame('skip', $dialog['fields'][0]['default']);
        $this->assertSame(['notice', $proposed], [$dialog['fields'][1]['type'], $dialog['fields'][1]['text']]);
        $this->assertSame(
            ['Zdroj navrhuje způsob Nepřevádí se — akce Způsob ho nabídne, rozhodnutí je na tobě. Důvod: ' . TestSystemConnector::COST_CENTERS_UNUSED],
            array_values(array_filter($this->notices(self::CC), static fn (string $text): bool => str_starts_with($text, 'Zdroj navrhuje'))),
        );
        // Oblast bez návrhu má dialog jako dřív.
        $plain = $this->dialog(self::BA);
        $this->assertNull($plain['fields'][0]['default'] ?? null);
        $this->assertCount(1, $plain['fields']);

        // Jiný způsob návrh nemaže: dialog ukazuje zvolený způsob a návrh zůstává jako informace.
        $this->changeMode(self::CC, 'manual');
        $this->assertSame(['manual', 'skip'], [(string) $this->area(self::CC)['mode'], $this->proposal(self::CC)[0]]);
        $dialog = $this->dialog(self::CC);
        $this->assertSame('manual', $dialog['fields'][0]['default']);
        $this->assertSame($proposed, $dialog['fields'][1]['text']);
        $this->assertContains(
            'Zdroj navrhuje způsob Nepřevádí se. Důvod: ' . TestSystemConnector::COST_CENTERS_UNUSED,
            $this->notices(self::CC),
        );

        // Zvolený způsob shodný s návrhem: není co připomínat.
        $this->changeMode(self::CC, 'skip');
        $this->assertSame('skip', $this->proposal(self::CC)[0]);
        $dialog = $this->dialog(self::CC);
        $this->assertSame('skip', $dialog['fields'][0]['default']);
        $this->assertCount(1, $dialog['fields']);
        $this->assertSame([], array_values(array_filter($this->notices(self::CC), static fn (string $text): bool => str_starts_with($text, 'Zdroj navrhuje'))));
    }
}
