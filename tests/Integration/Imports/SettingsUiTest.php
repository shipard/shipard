<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\AreasViewer;
use Shipard\Module\Imports\Core\Ui\SourcesViewer;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithoutMaps;

/**
 * Oblast Parametry zdroje dat v přehledu převodu (#185 D73, task U8):
 * plán po parametrech v detailu oblasti (i dřív, než někdo zvolí způsob)
 * a v záložce Kroky, upozornění, proč návrhy zdroje nejdou přečíst,
 * a rada „Další krok“ slovy parametrů.
 */
class SettingsUiTest extends ImportMapsTestCase
{
    private const USER = 7;
    private const MONTH = 'První měsíc fiskálního roku';
    private const CURRENCY = 'Domácí měna';
    private const VAT = 'Agenda DPH';

    private ConfigRuntime $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
    }

    /**
     * Snímek s `config/options.json`, první rok a obnovené mapy; parametry
     * oblasti jsou nerozhodnuté až na `$values`.
     *
     * @param array<string, mixed>|string $options obsah souboru (text = jak je, i neplatný JSON)
     * @param array<string, mixed> $values rozhodnuté parametry
     */
    private function prepare(array|string $options, array $values = []): void
    {
        $this->loadSnapshot(configFiles: [
            TestSystemConnector::OPTIONS_FILE => is_string($options) ? $options : json_encode($options, JSON_THROW_ON_ERROR),
        ]);
        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
        $this->refresher()->refresh($this->code);
        $this->openParameters($values);
        // Řádky oblastí zakládá provisioner při `ds-upgrade` — nerozhodnutá oblast ho v testu nemá.
        (new AreaStore($this->db))->ensure(ConversionPlan::fromConfig($this->config));
    }

    /** @return array<string, mixed> detail oblasti Parametry */
    private function areaDetail(?ImportConnectors $connectors = null): array
    {
        $viewer = new class ($this->db, AreaStore::TABLE, $connectors ?? $this->connectors()) extends AreasViewer {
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
        return $viewer->renderDetail((int) $this->area(self::AREA_PARAMETERS)['id']);
    }

    /** @return array<string, mixed> detail zdroje převodu */
    private function sourceDetail(): array
    {
        $viewer = new class ($this->db, RawRegistry::SOURCES, $this->connectors()) extends SourcesViewer {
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
        return $viewer->renderDetail((int) $this->sourceRow($this->code)['id']);
    }

    /**
     * @param array<string, mixed> $detail
     * @return list<array<string, mixed>> bloky tabu (i uvnitř `composite`)
     */
    private static function blocksOf(array $detail, string $tabId, ?string $type = null): array
    {
        foreach ($detail['tabs'] as $tab) {
            if ($tab['id'] !== $tabId) {
                continue;
            }
            $blocks = $tab['content']['type'] === 'composite' ? $tab['content']['blocks'] : [$tab['content']];
            return array_values(array_filter($blocks, static fn (array $block): bool => $type === null || $block['type'] === $type));
        }
        return [];
    }

    /**
     * @param array<string, mixed> $table blok `table`
     * @return list<list<string>> řádky jako seznamy buněk v pořadí sloupců
     */
    private static function cells(array $table): array
    {
        $ids = array_column($table['columns'], 'id');
        return array_map(
            static fn (array $row): array => array_map(static fn (string $id): string => (string) $row[$id], $ids),
            $table['rows'],
        );
    }

    public function testUndecidedAreaShowsWhatTheSourceWouldGive(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur', 'vatPayer' => true], ['economy.homeCurrency' => 'czk']);

        $detail = $this->areaDetail();
        $this->assertSame(['Parametry zdroje dat', 'Úvodní nastavení'], [$detail['title'], $detail['subtitle']]);
        $this->assertSame([['label' => 'Nerozhodnuto', 'style' => 'concept']], $detail['badges']);
        $this->assertSame(['overview', 'plan'], array_column($detail['tabs'], 'id'));
        // Oblast nemá mapu ani cílovou tabulku — nerozhoduje se v položkách.
        $this->assertSame([], $detail['actions'] ?? []);

        $properties = self::blocksOf($detail, 'overview', 'properties')[0];
        $items = array_column($properties['groups'][0]['items'], 'value', 'label');
        $this->assertSame(self::MONTH . ', ' . self::CURRENCY . ', ' . self::VAT, $items['Parametry']);
        $this->assertArrayNotHasKey('Cílová tabulka', $items);

        $plan = self::blocksOf($detail, 'plan');
        $this->assertSame(['hint', 'table', 'notice'], array_column($plan, 'type'));
        $this->assertSame('Způsob oblasti zatím nikdo nezvolil — tabulka ukazuje, co by oblast dostala ze zdroje.', $plan[0]['text']);
        $this->assertSame(
            ['Parametr', 'Hodnota ze zdroje', 'Hodnota ve zdroji dat', 'Důvod', 'Co Převést udělá'],
            array_column($plan[1]['columns'], 'label'),
        );
        $this->assertSame([
            [self::MONTH, '4', 'nerozhodnuto', 'options.json: firstFiscalYearMonth = 4', 'Nastavit'],
            [self::CURRENCY, 'eur', 'czk', 'options.json: currency = "eur"', 'Konflikt — zůstává, jak je'],
            [self::VAT, 'Ano', 'nerozhodnuto', 'options.json: vatPayer = true', 'Nastavit'],
        ], self::cells($plan[1]));
        $this->assertStringStartsWith('Parametr economy.homeCurrency je ve zdroji dat už rozhodnutý (czk), zdroj navrhuje eur.', $plan[2]['text']);

        // Stav plánu návrhy nerozhodnuté oblasti nepočítá — záložka Kroky její tabulku parametrů nemá
        // (Parametry osnovy v dalším kroku jsou plněné ručně a tabulku mají).
        $hints = array_column(self::blocksOf($this->sourceDetail(), 'steps', 'hint'), 'text');
        $this->assertNotContains('Parametry zdroje dat — parametry', $hints);
        $this->assertContains('Parametry osnovy — parametry', $hints);
    }

    public function testSourceModeTellsTheFindingsInTheAreaAndInTheSteps(): void
    {
        // Měsíc 13 neprojde validací Nastavení, měnu zdroj nenavrhuje.
        $this->prepare(['firstFiscalYearMonth' => 13, 'vatPayer' => false]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);

        $detail = $this->areaDetail();
        $this->assertSame([['label' => 'K převedení', 'style' => 'edit']], $detail['badges']);
        $plan = self::blocksOf($detail, 'plan');
        $this->assertSame(['table', 'notice', 'notice'], array_column($plan, 'type'));
        $rows = self::cells($plan[0]);
        $this->assertSame([
            [self::MONTH, '13', 'nerozhodnuto', 'options.json: firstFiscalYearMonth = 13', 'Neplatný návrh'],
            [self::CURRENCY, '—', 'nerozhodnuto', '', 'Chybí — zdroj nic nenavrhuje'],
            [self::VAT, 'Ne', 'nerozhodnuto', 'options.json: vatPayer = false', 'Nastavit'],
        ], $rows);
        $this->assertStringStartsWith('Hodnota 13, kterou zdroj navrhuje pro parametr economy.fiscalYearStartMonth, není platná:', $plan[1]['text']);
        $this->assertSame('Zdroj hodnotu parametru economy.homeCurrency nenavrhuje — rozhodni ho v Nastavení.', $plan[2]['text']);
        $this->assertContains(
            'Oblast má nálezy (2), které Převést nevyřeší — dokud trvají, nejde označit Hotovo. Podívej se do plánu převodu.',
            array_column(self::blocksOf($detail, 'overview', 'notice'), 'text'),
        );

        // Záložka Kroky: pod krokem Úvodní nastavení tatáž tabulka parametrů.
        $source = $this->sourceDetail();
        $steps = self::blocksOf($source, 'steps');
        $hints = array_column(array_filter($steps, static fn (array $block): bool => $block['type'] === 'hint'), 'text');
        $this->assertSame(['Parametry zdroje dat — parametry', 'Parametry osnovy — parametry', 'Střediska — zdroj navrhuje: Ze zdroje — Doklady se střediskem v převáděném období: 5.'], array_values($hints));
        $tables = array_values(array_filter($steps, static fn (array $block): bool => $block['type'] === 'table'));
        $this->assertSame($rows, self::cells($tables[1]));

        // Další krok mluví o parametrech, ne o rozhodnutích mapy.
        $next = self::blocksOf($source, 'overview', 'notice')[0];
        $this->assertSame('Další krok: Úvodní nastavení — Parametry zdroje dat: Převést', $next['title']);
        $this->assertStringStartsWith('Parametry zdroje dat neodpovídají tomu, co navrhuje zdroj.', $next['text']);
    }

    public function testManualModeWaitsForTheParametersInSettings(): void
    {
        $this->prepare(['firstFiscalYearMonth' => 4, 'currency' => 'eur'], ['economy.homeCurrency' => 'czk']);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Manual, self::USER);

        $detail = $this->areaDetail();
        $this->assertSame([['label' => 'K rozhodnutí', 'style' => 'edit']], $detail['badges']);
        // Ručně plněná oblast návrhy zdroje nečte — tabulka je bez nich.
        $plan = self::blocksOf($detail, 'plan');
        $this->assertSame(['table'], array_column($plan, 'type'));
        $this->assertSame(['Parametr', 'Hodnota ve zdroji dat', 'Co Převést udělá'], array_column($plan[0]['columns'], 'label'));
        $this->assertSame([
            [self::MONTH, 'nerozhodnuto', 'Rozhodnout v Nastavení'],
            [self::CURRENCY, 'czk', 'Beze změny'],
            [self::VAT, 'nerozhodnuto', 'Rozhodnout v Nastavení'],
        ], self::cells($plan[0]));
        $this->assertContains(
            'Parametry oblasti čekají na rozhodnutí (2) — nastav je v Nastavení → Nastavení zdroje dat.'
            . ' Oblast půjde označit Hotovo, až budou rozhodnuté všechny.',
            array_column(self::blocksOf($detail, 'overview', 'notice'), 'text'),
        );

        $next = self::blocksOf($this->sourceDetail(), 'overview', 'notice')[0];
        $this->assertSame('Další krok: Úvodní nastavení — Parametry zdroje dat: rozhodnout parametry (2)', $next['title']);
        $this->assertSame('Parametry zdroje dat čekají na rozhodnutí. Nastav je v Nastavení → Nastavení zdroje dat.', $next['text']);

        // Rozhodnuté parametry: oblast je připravená a nic nepřipomíná.
        $this->openParameters(['economy.fiscalYearStartMonth' => 1, 'economy.homeCurrency' => 'czk', 'economy.vatAgenda' => true]);
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Manual, self::USER);
        $detail = $this->areaDetail();
        $this->assertSame([['label' => 'Připraveno', 'style' => 'confirmed']], $detail['badges']);
        $this->assertSame([], self::blocksOf($detail, 'overview', 'notice'));
    }

    public function testDetailSaysWhyTheProposalsCannotBeRead(): void
    {
        // Konektor parametry nenavrhuje: nerozhodnutá oblast to jen řekne a plán nemá.
        $this->prepare(['firstFiscalYearMonth' => 4]);
        $without = new ImportConnectors([TestSystemConnector::KIND => new WithoutMaps()]);
        $detail = $this->areaDetail($without);
        $this->assertSame(['overview'], array_column($detail['tabs'], 'id'));
        $this->assertSame(
            [['info', 'Zdroj převodu parametry oblasti Parametry zdroje dat nenavrhuje — vyplň je ručně v Nastavení.']],
            array_map(static fn (array $notice): array => [$notice['tone'], $notice['text']], self::blocksOf($detail, 'overview', 'notice')),
        );

        // Konfigurační soubor není platný JSON: oblast plněná ze zdroje stojí a detail řekne proč.
        $this->prepare('{"firstFiscalYearMonth": ');
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $detail = $this->areaDetail();
        $this->assertSame(['overview'], array_column($detail['tabs'], 'id'));
        $this->assertSame(
            [['warning', 'Parametry oblasti Parametry zdroje dat nejdou ze zdroje převodu přečíst — nejdřív načti nový snímek.']],
            array_map(static fn (array $notice): array => [$notice['tone'], $notice['text']], self::blocksOf($detail, 'overview', 'notice')),
        );
        $hints = array_column(self::blocksOf($detail, 'overview', 'hint'), 'text');
        $this->assertCount(1, $hints);
        $this->assertStringContainsString(TestSystemConnector::OPTIONS_FILE, $hints[0]);
    }
}
