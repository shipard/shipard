<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\DocumentLoader;
use Shipard\Api\Request;
use Shipard\Api\ViewerLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Viewer\ViewerRegistry;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\SourceForm;

/**
 * Sekce „Import dat“ proti skutečné databázi (#185 task U4, U9, U11): výběr
 * prvního převáděného roku ve formuláři zdroje a jeho uložení, které
 * přepočítá statistiku map, a viewery zdrojů, map a položek pro správce.
 */
class ImportUiTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';

    private ConfigRuntime $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
    }

    private function prepare(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
    }

    // ── První převáděný rok ────────────────────────────────────────────────

    /** @return array<string, mixed> prvek výběru roku z definice formuláře */
    private function yearField(ImportConnectors $connectors): array
    {
        $form = new class ('imports_core_sources', $connectors) extends SourceForm {
            public function __construct(string $table, private readonly ImportConnectors $registry)
            {
                parent::__construct($table);
            }

            protected function connectors(): ImportConnectors
            {
                return $this->registry;
            }
        };
        $form->setDb($this->db);
        $form->setConfig($this->config);
        $form->setDsConfig($this->dsConfig);
        $form->setLanguage('cs');
        $form->setTableDef($this->tables[RawRegistry::SOURCES]);

        $definition = json_decode((string) json_encode($form->buildFormDefinition($this->sourceRow($this->code), false)->toArray()), true);
        $found = null;
        $walk = static function (array $node) use (&$walk, &$found): void {
            if (($node['column'] ?? null) === 'first_fiscal_year') {
                $found = $node;
                return;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($definition);
        $this->assertNotNull($found, 'pole prvního převáděného roku');
        return $found;
    }

    public function testSourceFormOffersTheFiscalYearsOfTheConnector(): void
    {
        $this->prepare();

        $field = $this->yearField($this->connectors());
        $this->assertSame('select', $field['type']);
        $this->assertEmpty($field['read_only'] ?? false);
        $this->assertSame(['2022', '2023', '2024'], array_column($field['options'], 'value'));
        // Každý rok s obdobím a počtem dokladů (D33).
        $this->assertSame('Rok 2022 (01.01.2022 – 31.12.2022), dokladů: 3', $field['options'][0]['label']);
        $this->assertStringEndsWith('dokladů: 2', $field['options'][2]['label']);

        // Bez konektoru roky nejsou a pole je jen ke čtení.
        $field = $this->yearField(new ImportConnectors());
        $this->assertTrue($field['read_only']);
        $this->assertSame([], $field['options']);
    }

    public function testSavingTheFirstYearSetsThePeriodAndRefreshesTheMaps(): void
    {
        $this->prepare();
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $gateway = new TableGateway(
            RawRegistry::SOURCES,
            $this->db->getDibiConnection(),
            new DocumentRegistry([[
                'table' => RawRegistry::SOURCES,
                'class' => \Shipard\Module\Test\ImportConnector\TestSourceDocument::class,
            ]]),
            null,
            $this->config,
            $this->dsConfig,
            tableDef: $this->tables[RawRegistry::SOURCES],
        );
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['C']);

        // Rok, který zdroj nemá, neprojde.
        $unknown = $gateway->saveDocument(['id' => $sourceId, 'first_fiscal_year' => '1999']);
        $this->assertFalse($unknown->isSuccess());
        $this->assertSame(['first_fiscal_year', 'year_unknown'], [$unknown->getValidation()->getErrors()[0]->column, $unknown->getValidation()->getErrors()[0]->code]);

        $saved = $gateway->saveDocument(['id' => $sourceId, 'first_fiscal_year' => '2023']);
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $source = $this->sourceRow($this->code);
        $this->assertSame(['2023', '2023-01-01'], [$source['first_fiscal_year'], substr((string) $source['convert_from'], 0, 10)]);
        // Uložení obnovilo mapy: statistika je za nové období.
        $this->assertSame('2023-01-01', substr((string) $this->map(self::CC)['period_from'], 0, 10));
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['C']);
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::BA)['Z']);

        // Zrušení roku vrací celou historii.
        $this->assertTrue($gateway->saveDocument(['id' => $sourceId, 'first_fiscal_year' => ''])->isSuccess());
        $source = $this->sourceRow($this->code);
        $this->assertSame([null, null], [$source['first_fiscal_year'], $source['convert_from']]);
        $this->assertNull($this->map(self::CC)['period_from']);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['C']);

        // Zdroje zakládá jen načtení snímku.
        $insert = $gateway->saveDocument(['code' => 'testSystem-manual', 'first_fiscal_year' => '2023']);
        $this->assertSame('system_managed', $insert->getValidation()->getErrors()[0]->code);
    }

    // ── Viewery ────────────────────────────────────────────────────────────

    public function testViewersShowSourcesMapsAndEntriesToAnAdministratorOnly(): void
    {
        $this->prepare();
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $registry = ViewerLoader::load($this->dsConfig, $resolver, 'cs');
        $registry->setTables($this->tables);
        $controller = new ViewerController();
        $admin = new AuthContext(true, 1, 'session', 'shpd_st_test', isAdmin: true);
        $rows = function (string $viewer, array $query, AuthContext $auth) use ($controller, $registry): array {
            $request = Request::fromArray('GET', "/_ui/viewer/{$viewer}/rows", $query, '', []);
            return $controller->rows($viewer, $request, $auth, $registry, $this->tables, $this->db, $this->config, 'cs')->getPayload();
        };
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $mapId = (int) $this->map(self::CC)['id'];

        // Tabulky jsou jen pro správce.
        $denied = $rows('imports.core.mapEntries', [], new AuthContext(true, 2, 'session', 'shpd_st_test', isAdmin: false));
        $this->assertSame('FORBIDDEN_ADMIN_ONLY', $denied['error']['code']);

        // Zdroj bez konektoru ve zdroji dat to řekne už v seznamu.
        $source = $this->rowById($rows('imports.core.sources', ['search' => $this->code->code()], $admin), $sourceId);
        $this->assertContains('chybí konektor', array_column($source['t2'], 'text'));

        // Mapa s návrhy ke schválení.
        $map = $this->rowById($rows('imports.core.maps', ['filter' => ['source' => (string) $sourceId]], $admin), $mapId);
        $this->assertContains('Navrženo: 4', array_column($map['t2'], 'text'));
        $this->assertSame('edit', $map['stateStyle']);

        // Položky v tabulce: seznam se otevře na první neprázdné záložce (S návrhem) —
        // starý údaj, cíl popiskem záznamu a důvod návrhu (#225 D10).
        $payload = $rows('imports.core.mapEntries', ['layout' => 'grid', 'filter' => ['map' => (string) $mapId]], $admin)['data'];
        $this->assertSame('proposed', $payload['bottomTabs']['active']);
        $cells = [];
        foreach ($payload['rows'] as $row) {
            $cells[substr((string) $row['cells']['source'][0]['text'], strlen($this->prefix))] = $row['cells'];
        }
        $this->assertSame(['A', 'B', 'C', 'D'], array_keys($cells));
        $this->assertSame('primary', $cells['A']['source'][0]['class']);
        // Cíl je u mapy s lookupem cílové tabulky výběr (#225 D9) — drží navržený záznam;
        // bez sloupce Akce říká zástupný text, co se s položkou stane.
        $this->assertSame(['primary' => $this->prefix . 'A — Target cost center'], $cells['A']['target']['choice']['resolved']);
        $this->assertSame($this->prefix . 'B (založí se)', $cells['B']['target']['choice']['placeholder']);
        $this->assertSame('Nepřevádí se', $cells['D']['target']['choice']['placeholder']);
        $this->assertSame('Stejný kód v cíli', $cells['A']['reason']);
        $this->assertSame('V cíli neexistuje — založit podle zdroje', $cells['B']['reason']);
        $this->assertSame('Ve zdroji nikdy nepoužito', $cells['D']['reason']);

        // Záložka Vybrané a rozhodnutí bez cíle v datech.
        $this->store->updateEntry((int) $this->entries(self::CC)['B']['id'], ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'Q']);
        $approved = $rows('imports.core.mapEntries', ['layout' => 'grid', 'filter' => ['map' => (string) $mapId, 'bottomTab' => 'chosen']], $admin)['data']['rows'];
        $this->assertCount(1, $approved);
        // Cíl, který cílová tabulka nezná, výběr pojmenuje — vybrat jde jiný.
        $this->assertSame([null, '@' . $this->prefix . 'Q — ve zdroji dat není'], [$approved[0]['cells']['target']['choice']['value'], $approved[0]['cells']['target']['choice']['placeholder']]);

        // Schválené „založit“ (D68): bez řádku v cíli klíč s dovětkem, s řádkem
        // s původem položky popisek záznamu z cíle.
        $this->store->updateEntry((int) $this->entries(self::CC)['C']['id'], ['state' => 'approved', 'action' => 'create']);
        $created = fn (): mixed => $this->rowById(
            $rows('imports.core.mapEntries', ['layout' => 'grid', 'filter' => ['map' => (string) $mapId, 'action' => 'create', 'bottomTab' => 'chosen']], $admin),
            (int) $this->entries(self::CC)['C']['id'],
        )['cells']['target'];
        $this->assertSame([['text' => $this->prefix . 'C (založí se)', 'class' => 'muted']], $created());
        $this->db->insertRow(self::COST_CENTERS, [
            'code' => $this->prefix . 'C', 'name' => 'Converted', 'docState' => 40, 'docStateMain' => 3,
            'source_kind' => 'import.' . $this->code->kind, 'source_ref' => $this->prefix . 'C',
        ]);
        $this->assertSame([['text' => $this->prefix . 'C — Converted']], $created());

        // Detail zdroje: evidence s odkazem na stránku Převod dat (D100); že druh zdroje
        // nemá konektor (zkompilovaná konfigurace zdroje dat `testSystem` nezná), řekne souhrn.
        $detail = $controller->detail('imports.core.sources', $sourceId, $admin, $registry, $this->tables, $this->db, $this->config, 'cs',
            DocumentLoader::load($this->dsConfig, $resolver), $this->dsConfig)->getPayload()['data'];
        $this->assertSame(['overview', 'years', 'maps', 'snapshots', 'jobs'], array_column($detail['detail']['tabs'], 'id'));
        $overview = json_encode($detail, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Převod řídí stránka Převod dat', (string) $overview);
        $this->assertStringContainsString('testSystem — chybí konektor', (string) $overview);
        $this->assertContains(
            ['kind' => 'open_page', 'target' => ['pageId' => 'imports.core.conversion']],
            array_map(static fn (array $action): array => ['kind' => $action['kind'], 'target' => $action['target'] ?? null], $detail['detail']['actions'] ?? []),
        );
    }

    /**
     * Filtr, štítek a odznak „Cíl neexistuje“ (#195 D154): schválené
     * „zmapovat“ na cíl, který v cílové tabulce není — napříč mapami
     * s různými cílovými tabulkami, zúžené filtrem Mapa; cíl v archivu
     * existuje.
     */
    /**
     * Seznam Položky map (#225 D10): záložky nad seznamem místo filtrů
     * Potřeba, Stav a K rozhodnutí — každá položka mapy je právě v jedné,
     * počet záložky se rovná jejím řádkům a seznam se otevírá na první
     * neprázdné; pod záložkami je věta, lišta vede zpět na stránku Převod
     * dat a sloupce se zvolenou mapou sloupec Mapa nemají.
     */
    public function testEntriesListHasTabsWithCountsAndLinksBackToThePage(): void
    {
        $this->prepare();
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $registry = ViewerLoader::load($this->dsConfig, $resolver, 'cs');
        $registry->setTables($this->tables);
        $controller = new ViewerController();
        $admin = new AuthContext(true, 1, 'session', 'shpd_st_test', isAdmin: true);
        $meta = fn (): array => $controller->meta('imports.core.mapEntries', $admin, $registry, $this->tables, $this->db, $this->config, 'cs')->getPayload()['data'];
        $meta = $meta();
        $this->assertSame([], array_values(array_intersect(['need', 'state', 'pending', 'conflict'], array_column($meta['filters'], 'id'))));
        $this->assertSame('top', $meta['bottomTabs']['placement']);
        $this->assertSame(
            [['conflicts', 'Konflikty', true], ['proposed', 'S návrhem', false], ['toChoose', 'K výběru', false], ['chosen', 'Vybrané', false], ['skipped', 'Nepřevádí se', false], ['other', 'Ostatní', false]],
            array_map(static fn (array $tab): array => [$tab['id'], $tab['label'], $tab['hideEmpty'] ?? false], $meta['bottomTabs']['tabs']),
        );
        $toolbar = $meta['toolbar'];
        $this->assertSame(['edit', 'openConversion'], array_column($toolbar, 'id'));
        $this->assertSame(['Převod dat', 'open_page', ['pageId' => 'imports.core.conversion']], [$toolbar[1]['label'], $toolbar[1]['kind'], $toolbar[1]['target']]);
        // Bez zvolené mapy obecné názvy a sloupec Mapa.
        $this->assertSame(['Starý údaj', 'Mapa', 'Použito u', 'Cíl', 'Proč'], array_column($meta['grid']['columns'], 'label'));

        $mapId = (int) $this->map(self::CC)['id'];
        $rows = function (array $filter) use ($controller, $registry, $admin): array {
            $request = Request::fromArray('GET', '/_ui/viewer/imports.core.mapEntries/rows', ['layout' => 'grid', 'filter' => $filter], '', []);
            return $controller->rows('imports.core.mapEntries', $request, $admin, $registry, $this->tables, $this->db, $this->config, 'cs')->getPayload()['data'];
        };
        // Různé položky do různých záložek: A schválená, B bez návrhu, C „nepřevádět“, D mimo snímek.
        $entries = $this->entries(self::CC);
        $this->store->updateEntry((int) $entries['A']['id'], ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A']);
        $this->store->updateEntry((int) $entries['B']['id'], ['state' => 'unmapped', 'action' => null, 'target_ref' => null, 'proposed_by' => null]);
        $this->store->updateEntry((int) $entries['C']['id'], ['state' => 'approved', 'action' => 'skip']);
        $this->db->updateWhere(MapStore::ENTRIES, ['present' => 0], '[id] = %i', (int) $entries['D']['id']);

        // Bez záložky v požadavku vybere server první neprázdnou zleva a řekne ji.
        $first = $rows(['map' => (string) $mapId]);
        $this->assertSame('toChoose', $first['bottomTabs']['active']);
        $counts = array_column($first['bottomTabs']['counts'], 'count', 'id');
        $this->assertSame(['conflicts' => 0, 'proposed' => 0, 'toChoose' => 1, 'chosen' => 1, 'skipped' => 1, 'other' => 1], $counts);
        // K výběru (#225 D21): obecná věta; když převod na žádnou položku nečeká, řekne, že to nespěchá.
        $generic = 'Shipard k nim návrh nemá. U každé vyber cíl, nebo zvol Nepřevádět.';
        $need = fn (string $map, string $key, int $value): bool
            => $this->db->updateWhere(MapStore::ENTRIES, ['need' => $value], '[id] = %i', (int) $this->entries($map)[$key]['id']) >= 0;
        $need(self::CC, 'B', 2);
        $this->assertSame(['type' => 'hint', 'text' => $generic], $rows(['map' => (string) $mapId])['header']);
        $need(self::CC, 'B', 1);
        $this->assertSame(['type' => 'hint', 'text' => $generic . ' Nemusíš hned.'], $rows(['map' => (string) $mapId])['header']);
        // Bez zvolené mapy se neví, na co převod čeká — jen obecná věta.
        $this->assertSame(['type' => 'hint', 'text' => $generic], $rows(['bottomTab' => 'toChoose'])['header']);
        // Účty mají větu z plánu oblasti: bez Dokladů účet počká, s Doklady na něj převod čeká.
        $accountsMap = (int) $this->map('accounts')['id'];
        $accounts = $this->entries('accounts');
        $account = (string) array_key_first($accounts);
        $this->store->updateEntry((int) $accounts[$account]['id'], ['state' => 'unmapped', 'action' => null, 'target_ref' => null, 'proposed_by' => null]);
        $this->db->updateWhere(MapStore::ENTRIES, ['need' => 0], '[map] = %i AND [id] <> %i', $accountsMap, (int) $accounts[$account]['id']);
        $accountsHint = fn (): array => $rows(['map' => (string) $accountsMap, 'bottomTab' => 'toChoose'])['header'];
        $need('accounts', $account, 1);
        $this->assertSame(
            ['type' => 'hint', 'text' => 'Vyber účet, nebo nech na později. Položky se převedou i bez něj a účet jim doplníš potom.'],
            $accountsHint(),
        );
        $need('accounts', $account, 2);
        $this->assertSame(['type' => 'hint', 'text' => 'Vyber účet. Doklady na něj čekají.'], $accountsHint());
        $first = $rows(['map' => (string) $mapId]);
        // Se zvolenou mapou sloupec Mapa není; oblast bez `entryColumns` má obecné názvy.
        $this->assertSame(['Starý údaj', 'Použito u', 'Cíl', 'Proč'], array_column($first['columns'], 'label'));

        // Každá položka mapy je právě v jedné záložce a počet záložky jsou její řádky.
        $seen = [];
        foreach (array_keys($counts) as $tab) {
            $payload = $rows(['map' => (string) $mapId, 'bottomTab' => $tab]);
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $payload['rows']);
            $this->assertCount($counts[$tab], $ids, $tab);
            $this->assertSame([], array_values(array_intersect($seen, $ids)), $tab);
            $seen = [...$seen, ...$ids];
        }
        sort($seen);
        $all = array_map(static fn (array $entry): int => (int) $entry['id'], array_values($entries));
        sort($all);
        $this->assertSame($all, $seen);
        $tabOf = function (string $letter) use ($rows, $mapId, $entries, $counts): ?string {
            foreach (array_keys($counts) as $tab) {
                if (in_array((int) $entries[$letter]['id'], array_map(static fn (array $row): int => (int) $row['id'], $rows(['map' => (string) $mapId, 'bottomTab' => $tab])['rows']), true)) {
                    return $tab;
                }
            }
            return null;
        };
        $this->assertSame(['chosen', 'toChoose', 'skipped', 'other'], [$tabOf('A'), $tabOf('B'), $tabOf('C'), $tabOf('D')]);

        // Řádek načtený po výběru v buňce nese nové počty i větu záložky.
        $request = Request::fromArray('GET', '/_ui/viewer/imports.core.mapEntries/rows/' . (int) $entries['B']['id'], ['layout' => 'grid', 'filter' => ['map' => (string) $mapId, 'bottomTab' => 'toChoose']], '', []);
        $single = $controller->row('imports.core.mapEntries', (int) $entries['B']['id'], $request, $admin, $registry, $this->tables, $this->db, $this->config, 'cs')->getPayload()['data'];
        $this->assertSame(1, array_column($single['bottomTabs']['counts'], 'count', 'id')['toChoose']);
        $this->assertSame('hint', $single['header']['type']);

        // Bez vybraného rozsahu jsou „Ostatní“ jen položky mimo snímek; s rozsahem i ty,
        // které převod nepotřebuje a rozhodnutí nemají.
        $this->db->updateWhere(MapStore::ENTRIES, ['need' => 0], '[id] = %i', (int) $entries['B']['id']);
        $this->assertSame('other', $tabOf('B'));
        // Platné rozhodnutí je vidět jako rozhodnutí i bez potřeby.
        $this->db->updateWhere(MapStore::ENTRIES, ['need' => 0], '[id] = %i', (int) $entries['A']['id']);
        $this->assertSame('chosen', $tabOf('A'));
    }

    public function testEntriesWhoseTargetDoesNotExistAreFilteredAndMarked(): void
    {
        $this->targetBankAccount('X');
        $this->prepare();
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $registry = ViewerLoader::load($this->dsConfig, $resolver, 'cs');
        $registry->setTables($this->tables);
        $controller = new ViewerController();
        $admin = new AuthContext(true, 1, 'session', 'shpd_st_test', isAdmin: true);
        $rows = function (array $query) use ($controller, $registry, $admin): array {
            $request = Request::fromArray('GET', '/_ui/viewer/imports.core.mapEntries/rows', $query, '', []);
            return $controller->rows('imports.core.mapEntries', $request, $admin, $registry, $this->tables, $this->db, $this->config, 'cs')->getPayload();
        };
        $ids = static fn (array $payload): array => array_map(static fn (array $row): int => (int) $row['id'], $payload['data']['rows']);
        $filtered = static function (array $filter) use ($rows, $ids): array {
            $found = $ids($rows(['layout' => 'grid', 'filter' => $filter]));
            sort($found);
            return $found;
        };
        $badges = fn (int $id): array => array_column($controller->detail('imports.core.mapEntries', $id, $admin, $registry, $this->tables, $this->db, $this->config, 'cs',
            DocumentLoader::load($this->dsConfig, $resolver), $this->dsConfig)->getPayload()['data']['detail']['badges'], 'label');
        $ccMap = (int) $this->map(self::CC)['id'];
        $a = (int) $this->entries(self::CC)['A']['id'];
        $b = (int) $this->entries(self::CC)['B']['id'];
        $x = (int) $this->entries(self::BA)['X']['id'];
        $missing = ['text' => 'Cíl neexistuje', 'class' => 'danger'];

        // Schválené „stejný kód“ s cílem v datech: filtr nic nedá, řádek je bez štítku.
        $this->store->updateEntry($a, ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A', 'proposed_by' => 'sameCode']);
        $this->store->updateEntry($x, ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'X', 'proposed_by' => 'sameCode']);
        $this->assertSame([], array_values(array_intersect($filtered(['targetMissing' => '1']), [$a, $x])));
        $this->assertSame('Stejný kód v cíli', $this->rowById($rows(['layout' => 'grid', 'filter' => ['map' => (string) $ccMap, 'bottomTab' => 'chosen']]), $a)['cells']['reason']);
        $this->assertNotContains('Cíl neexistuje', $badges($a));

        // Cíle zmizely: filtr je najde napříč mapami, s filtrem Mapa jen jednu; „ne“ je vynechá.
        $this->db->deleteWhere(self::COST_CENTERS, '[code] = %s', $this->prefix . 'A');
        $this->db->deleteWhere(self::BANK_ACCOUNTS, '[code] = %s', $this->prefix . 'X');
        $this->assertSame([min($a, $x), max($a, $x)], array_values(array_intersect($filtered(['targetMissing' => '1']), [$a, $x])));
        $this->assertSame([$a], $filtered(['targetMissing' => '1', 'map' => (string) $ccMap]));
        $without = $filtered(['targetMissing' => '0', 'map' => (string) $ccMap]);
        $this->assertNotContains($a, $without);
        $this->assertContains($b, $without);

        // Řádek v tabulce nese štítek ve sloupci Proč, v seznamu ve stavu; detail má odznak.
        $grid = $this->rowById($rows(['layout' => 'grid', 'filter' => ['map' => (string) $ccMap, 'bottomTab' => 'chosen']]), $a)['cells'];
        $this->assertSame([$missing, ['text' => 'Stejný kód v cíli']], $grid['reason']);
        $this->assertSame([null, '@' . $this->prefix . 'A — ve zdroji dat není'], [$grid['target']['choice']['value'], $grid['target']['choice']['placeholder']]);
        $this->assertContains($missing, $this->rowById($rows(['filter' => ['map' => (string) $ccMap, 'bottomTab' => 'chosen']]), $a)['t2']);
        $this->assertNotContains($missing, $this->rowById($rows(['filter' => ['map' => (string) $ccMap, 'bottomTab' => 'proposed']]), $b)['t2']);
        $this->assertSame(['Schváleno', 'Cíl neexistuje'], $badges($a));

        // Cíl v archivu existuje — štítek i odznak zmizí.
        $this->db->insertRow(self::COST_CENTERS, ['code' => $this->prefix . 'A', 'name' => 'Archived', 'docState' => 70, 'docStateMain' => 5]);
        $this->assertSame([], $filtered(['targetMissing' => '1', 'map' => (string) $ccMap]));
        $this->assertSame(['Schváleno'], $badges($a));
        $this->assertSame(['primary' => $this->prefix . 'A — Archived'], $this->rowById($rows(['layout' => 'grid', 'filter' => ['map' => (string) $ccMap, 'bottomTab' => 'chosen']]), $a)['cells']['target']['choice']['resolved']);
    }

    public function testAreasViewerAndTheLockOfAnAreaOnItsMapAndEntries(): void
    {
        $this->prepare();
        (new AreaStore($this->db))->ensure(ConversionPlan::fromConfig($this->config));
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $registry = ViewerLoader::load($this->dsConfig, $resolver, 'cs');
        $registry->setTables($this->tables);
        $controller = new ViewerController();
        $admin = new AuthContext(true, 1, 'session', 'shpd_st_test', isAdmin: true);
        $rows = function (AuthContext $auth) use ($controller, $registry): array {
            $request = Request::fromArray('GET', '/_ui/viewer/imports.core.areas/rows', [], '', []);
            return $controller->rows('imports.core.areas', $request, $auth, $registry, $this->tables, $this->db, $this->config, 'cs')->getPayload();
        };
        $detail = fn (string $viewer, int $id): array => $controller->detail($viewer, $id, $admin, $registry, $this->tables, $this->db, $this->config, 'cs',
            DocumentLoader::load($this->dsConfig, $resolver), $this->dsConfig)->getPayload()['data'];

        // Oblasti převodu jsou jen pro správce a jdou v pořadí plánu.
        $this->assertSame('FORBIDDEN_ADMIN_ONLY', $rows(new AuthContext(true, 2, 'session', 'shpd_st_test', isAdmin: false))['error']['code']);
        $this->assertSame(['Parametry zdroje dat', 'Fiskální roky', 'Vlastní firma', 'Parametry osnovy', 'Účty', 'Saldokonta', 'Bankovní účty', 'Pokladny', 'Střediska', 'Osoby', 'Jednotky', 'Druhy položek', 'Daňové skupiny', 'Položky', 'Druhy míst', 'Místa', 'Druhy dokladů', 'Číselné řady', 'Registrace DPH', 'Doklady'], array_column($rows($admin)['data']['rows'], 't1'));

        // Detail oblasti nabízí akci Způsob z `recordActions`; formulář oblast nemá.
        $areaId = (int) $this->area(self::CC)['id'];
        $area = $detail('imports.core.areas', $areaId);
        $this->assertSame(['Střediska', 'Číselníky'], [$area['detail']['title'], $area['detail']['subtitle']]);
        $this->assertContains('imports.core.mode', array_column($area['detail']['actions'] ?? [], 'id'));

        // Mapa a její položka řeknou svou oblast; zámek oblasti je na obou vidět.
        $mapId = (int) $this->map(self::CC)['id'];
        $entryId = (int) $this->entries(self::CC)['A']['id'];
        $map = (string) json_encode($detail('imports.core.maps', $mapId), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"label":"Oblast","value":"Střediska"', $map);
        $this->assertStringNotContainsString('označená jako hotová', $map);
        $this->assertStringContainsString('"label":"Oblast","value":"Střediska"', (string) json_encode($detail('imports.core.mapEntries', $entryId), JSON_UNESCAPED_UNICODE));

        (new AreaStore($this->db))->setLocked(self::CC, true, 1);
        $locked = 'Oblast Střediska je označená jako hotová — položky její mapy jsou jen ke čtení. Chceš-li je měnit, oblast odemkni.';
        $this->assertStringContainsString($locked, (string) json_encode($detail('imports.core.maps', $mapId), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString($locked, (string) json_encode($detail('imports.core.mapEntries', $entryId), JSON_UNESCAPED_UNICODE));
        // Mapa roků a její položky: o převodu rozhoduje první převáděný rok; položka
        // ukáže, kolik závislých záznamů konektor dodal, nebo proč rok založit nejde.
        $derived = 'O převodu roků rozhoduje první převáděný rok (akce Změnit výběr).';
        $years = $this->entries('fiscalYears');
        $this->assertStringContainsString($derived, (string) json_encode($detail('imports.core.maps', (int) $this->map('fiscalYears')['id']), JSON_UNESCAPED_UNICODE));
        $year = (string) json_encode($detail('imports.core.mapEntries', (int) $years['2023']['id']), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($derived, $year);
        $this->assertStringContainsString('"label":"Fiskální měsíce","value":"14"', $year);
        $this->assertStringContainsString(
            '"label":"Proč nejde založit","value":"Měsíce roku jsou ve zdroji neúplné."',
            (string) json_encode($detail('imports.core.mapEntries', (int) $years['2022']['id']), JSON_UNESCAPED_UNICODE),
        );
        // Zámek jedné oblasti se netýká map ostatních.
        $this->assertStringNotContainsString('označená jako hotová', (string) json_encode($detail('imports.core.maps', (int) $this->map('accounts')['id']), JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string, mixed> $payload odpověď `rows`
     * @return array<string, mixed>
     */
    private function rowById(array $payload, int $id): array
    {
        foreach ($payload['data']['rows'] ?? [] as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }
        $this->fail("řádek {$id} není ve výpisu: " . json_encode($payload));
    }
}
